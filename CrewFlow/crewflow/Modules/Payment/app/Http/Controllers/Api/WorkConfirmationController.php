<?php

namespace Modules\Payment\Http\Controllers\Api;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Traits\ApiResponse;
use Modules\Payment\Models\CompletionProof;
use Modules\Payment\Models\WorkConfirmation;
use Modules\Payment\Models\WorkLog;
use Modules\Shift\Models\Assignment;

/**
 * Work confirmations: after a shift the worker hands in the hours they really worked (start, end,
 * break) together with the confirmation signed by the client. Someone with shifts.dispatch approves
 * it — correcting the hours if needed — and only then the shift counts as worked (WorkLog, pay,
 * client billing). The approved hours are what the worker sees under "Working hours".
 */
class WorkConfirmationController extends Controller
{
    use ApiResponse;

    // ---- worker ---------------------------------------------------------------------------

    /** Every shift the worker is confirmed on, with where its work confirmation stands. */
    public function index(Request $request)
    {
        $assignments = Assignment::where('worker_id', $request->user()->id)
            ->whereIn('status', ['confirmed', 'completed'])
            ->with('shift.event')
            ->get()
            ->filter(fn ($a) => $a->shift);

        $ids = $assignments->pluck('id');
        $confirmations = WorkConfirmation::whereIn('assignment_id', $ids)->get()->keyBy('assignment_id');
        $logs = WorkLog::whereIn('assignment_id', $ids)->get()->keyBy('assignment_id');

        $order = ['todo' => 0, 'submitted' => 1, 'upcoming' => 2, 'approved' => 3];

        $rows = $assignments->map(function ($a) use ($confirmations, $logs) {
            $c = $confirmations->get($a->id);
            $log = $logs->get($a->id);
            $state = $c ? ($c->isApproved() ? 'approved' : 'submitted')
                : ($a->status === 'completed' ? 'approved' : ($a->shift->starts_at->isFuture() ? 'upcoming' : 'todo'));

            return [
                'assignment_id' => $a->id,
                'confirmation_id' => $c?->id,
                'state' => $state,
                'event_title' => $a->shift->event?->title,
                'shift_title' => $a->shift->title,
                'starts_at' => $a->shift->starts_at,
                'ends_at' => $a->shift->ends_at,
                'started_at' => $c?->started_at,
                'ended_at' => $c?->ended_at,
                'break_minutes' => $c?->break_minutes,
                'hours' => $c ? ($c->isApproved() && $log ? (float) $log->hours_worked : $c->hours()) : ($log ? (float) $log->hours_worked : null),
                'corrected' => $c && $c->isApproved() && ($c->started_at != $c->submitted_started_at || $c->ended_at != $c->submitted_ended_at || $c->break_minutes != $c->submitted_break_minutes),
                'admin_note' => $c?->admin_note,
                'has_file' => (bool) $c?->file_path,
                'file_extension' => $c?->file_path ? pathinfo($c->file_path, PATHINFO_EXTENSION) : null,
            ];
        });

        return $this->success(
            $rows->sort(fn ($x, $y) => [$order[$x['state']], $y['starts_at']] <=> [$order[$y['state']], $x['starts_at']])->values()
        );
    }

    public function store(Request $request, Assignment $assignment)
    {
        abort_unless($assignment->worker_id === $request->user()->id, 403);

        if ($assignment->status !== 'confirmed') {
            return $this->error('Only a confirmed shift can be reported.', 422);
        }
        if (WorkConfirmation::where('assignment_id', $assignment->id)->exists()) {
            return $this->error('The hours of this shift were already handed in.', 422);
        }
        if ($assignment->shift->starts_at->isFuture()) {
            return $this->error('This shift has not started yet.', 422);
        }

        $data = $this->validateHours($request);
        $start = Carbon::parse($data['started_at']);
        $end = Carbon::parse($data['ended_at']);
        $break = (int) ($data['break_minutes'] ?? 0);

        if ($problem = $this->hoursProblem($start, $end, $break)) {
            return $this->error($problem, 422);
        }

        $confirmation = WorkConfirmation::create([
            'assignment_id' => $assignment->id,
            'worker_id' => $assignment->worker_id,
            'shift_id' => $assignment->shift_id,
            'started_at' => $start,
            'ended_at' => $end,
            'break_minutes' => $break,
            'submitted_started_at' => $start,
            'submitted_ended_at' => $end,
            'submitted_break_minutes' => $break,
            // The signed confirmation is optional — it can be added later, while the company has not approved yet.
            'file_path' => $request->hasFile('file') ? $request->file('file')->store('work-confirmations', 'local') : null,
        ]);

        return $this->success(['id' => $confirmation->id, 'hours' => $confirmation->hours()], 'Hours handed in', 201);
    }

    /**
     * The worker corrects what they handed in (times, break, and/or a new file) — only while the company
     * has not approved it. Without a new file the one already there stays.
     */
    public function update(Request $request, WorkConfirmation $confirmation)
    {
        abort_unless($confirmation->worker_id === $request->user()->id, 403);

        if ($confirmation->isApproved()) {
            return $this->error('The company already approved these hours — they can no longer be changed.', 422);
        }

        $data = $this->validateHours($request);
        $start = Carbon::parse($data['started_at']);
        $end = Carbon::parse($data['ended_at']);
        $break = (int) ($data['break_minutes'] ?? 0);

        if ($problem = $this->hoursProblem($start, $end, $break)) {
            return $this->error($problem, 422);
        }

        $changes = [
            'started_at' => $start,
            'ended_at' => $end,
            'break_minutes' => $break,
            // Nobody has corrected it yet, so the worker's latest version is what was "handed in".
            'submitted_started_at' => $start,
            'submitted_ended_at' => $end,
            'submitted_break_minutes' => $break,
        ];

        if ($request->hasFile('file')) {
            $old = $confirmation->file_path;
            $changes['file_path'] = $request->file('file')->store('work-confirmations', 'local');
            if ($old) {
                Storage::disk('local')->delete($old);
            }
        }

        $confirmation->update($changes);

        return $this->success(['id' => $confirmation->id, 'hours' => $confirmation->hours()], 'Hours updated');
    }

    private function validateHours(Request $request): array
    {
        return $request->validate([
            'started_at' => ['required', 'date'],
            'ended_at' => ['required', 'date', 'after:started_at'],
            'break_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'file' => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png'],
        ]);
    }

    private function hoursProblem(Carbon $start, Carbon $end, int $break): ?string
    {
        if ($start->diffInMinutes($end) > 24 * 60) {
            return 'A working day cannot be longer than 24 hours.';
        }
        if ($break >= $start->diffInMinutes($end)) {
            return 'The break is as long as the whole shift.';
        }

        return null;
    }

    /** The worker's approved hours in a period: ?from=YYYY-MM-DD&to=YYYY-MM-DD */
    public function hours(Request $request)
    {
        $data = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date']]);

        $logs = WorkLog::where('worker_id', $request->user()->id)
            ->whereBetween('work_date', [$data['from'], $data['to']])
            ->with('shift.event')
            ->orderBy('work_date')
            ->get();

        $confirmations = WorkConfirmation::whereIn('assignment_id', $logs->pluck('assignment_id'))->get()->keyBy('assignment_id');

        return $this->success($logs->map(function ($log) use ($confirmations) {
            $c = $confirmations->get($log->assignment_id);

            return [
                'assignment_id' => $log->assignment_id,
                'work_date' => $log->work_date->toDateString(),
                'event_title' => $log->shift?->event?->title,
                'shift_title' => $log->shift?->title,
                'hours_worked' => (float) $log->hours_worked,
                'started_at' => $c?->started_at,
                'ended_at' => $c?->ended_at,
                'break_minutes' => $c?->break_minutes,
            ];
        })->values());
    }

    public function download(Request $request, WorkConfirmation $confirmation)
    {
        abort_unless($confirmation->worker_id === $request->user()->id || $request->user()->can('shifts.dispatch'), 403);
        abort_unless($confirmation->file_path && Storage::disk('local')->exists($confirmation->file_path), 404);

        return Storage::disk('local')->download($confirmation->file_path);
    }

    // ---- company (shifts.dispatch) ---------------------------------------------------------

    /** ?status=submitted (default) | approved */
    public function review(Request $request)
    {
        $status = $request->query('status') === 'approved' ? 'approved' : 'submitted';

        $rows = WorkConfirmation::where('status', $status)
            ->with(['worker', 'shift.event'])
            ->orderByDesc($status === 'approved' ? 'reviewed_at' : 'created_at')
            ->limit(200)
            ->get()
            ->map(fn ($c) => [
                'id' => $c->id,
                'assignment_id' => $c->assignment_id,
                'status' => $c->status,
                'worker_id' => $c->worker_id,
                'worker_name' => $c->worker?->name,
                'event_title' => $c->shift?->event?->title,
                'shift_title' => $c->shift?->title,
                'scheduled_starts_at' => $c->shift?->starts_at,
                'scheduled_ends_at' => $c->shift?->ends_at,
                'started_at' => $c->started_at,
                'ended_at' => $c->ended_at,
                'break_minutes' => $c->break_minutes,
                'hours' => $c->hours(),
                'submitted_started_at' => $c->submitted_started_at,
                'submitted_ended_at' => $c->submitted_ended_at,
                'submitted_break_minutes' => $c->submitted_break_minutes,
                'has_file' => (bool) $c->file_path,
                'file_extension' => $c->file_path ? pathinfo($c->file_path, PATHINFO_EXTENSION) : null,
                'admin_note' => $c->admin_note,
                'reviewed_at' => $c->reviewed_at,
                'submitted_at' => $c->created_at,
            ]);

        return $this->success($rows);
    }

    /**
     * Approves the hours, optionally corrected (started_at / ended_at / break_minutes). This is the
     * moment the shift counts as worked: WorkLog (pay, client billing), the proof, and the
     * assignment turns "completed". Once approved it is final.
     */
    public function approve(Request $request, WorkConfirmation $confirmation)
    {
        if ($confirmation->isApproved()) {
            return $this->error('This one is already approved.', 422);
        }

        $data = $request->validate([
            'started_at' => ['nullable', 'date'],
            'ended_at' => ['nullable', 'date'],
            'break_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'admin_note' => ['nullable', 'string', 'max:1000'],
        ]);

        $start = isset($data['started_at']) ? Carbon::parse($data['started_at']) : $confirmation->started_at;
        $end = isset($data['ended_at']) ? Carbon::parse($data['ended_at']) : $confirmation->ended_at;
        $break = (int) ($data['break_minutes'] ?? $confirmation->break_minutes);

        if ($end->lessThanOrEqualTo($start)) {
            return $this->error('The end must be after the start.', 422);
        }
        if ($start->diffInMinutes($end) > 24 * 60 || $break >= $start->diffInMinutes($end)) {
            return $this->error('Check the hours: at most 24 hours, and the break must be shorter than the shift.', 422);
        }

        $assignment = $confirmation->assignment;
        $shift = $assignment->shift;
        $hours = WorkConfirmation::hoursBetween($start, $end, $break);

        DB::transaction(function () use ($confirmation, $assignment, $shift, $start, $end, $break, $hours, $data, $request) {
            $baseAmount = $shift->rate_type === 'hourly'
                ? round($hours * (float) $shift->hourly_rate, 2)
                : (float) $shift->fixed_amount;
            $transport = (float) ($assignment->transport_amount ?? 0);

            WorkLog::updateOrCreate(['assignment_id' => $assignment->id], [
                'worker_id' => $assignment->worker_id,
                'shift_id' => $shift->id,
                'hours_worked' => $hours,
                'base_amount' => $baseAmount,
                'transport_amount' => $transport,
                'total_amount' => $baseAmount + $transport,
                'work_date' => $start->toDateString(),
            ]);

            CompletionProof::updateOrCreate(['assignment_id' => $assignment->id], [
                'proof_type' => $confirmation->file_path ? 'uploaded_document' : 'hours_only',
                'file_path' => $confirmation->file_path,
            ]);

            $assignment->update(['status' => 'completed']);

            $confirmation->update([
                'started_at' => $start,
                'ended_at' => $end,
                'break_minutes' => $break,
                'status' => 'approved',
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'admin_note' => $data['admin_note'] ?? null,
            ]);
        });

        return $this->success(['id' => $confirmation->id, 'hours' => $hours], 'Approved');
    }
}
