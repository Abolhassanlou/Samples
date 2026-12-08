<?php

namespace Modules\Payment\Http\Controllers\Api;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Traits\ApiResponse;
use Modules\Payment\Models\CompletionProof;
use Modules\Payment\Models\WorkConfirmation;
use Modules\Payment\Models\WorkLog;
use Modules\Payment\Models\WorkLogCost;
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

    /** The branches the logged-in user is restricted to (null = every branch). */
    private function allowedBranches(): ?array
    {
        return \Modules\Organization\Services\BranchAccessService::make()->allowedFor(request()->user());
    }

    /** Hours of a branch that is not one of theirs: not there for them. */
    private function guardBranch($branchId): void
    {
        abort_unless(\Modules\Organization\Services\BranchAccessService::make()->canAccess(request()->user(), $branchId), 404);
    }

    /** ?status=submitted (default) | approved */
    public function review(Request $request)
    {
        $status = $request->query('status') === 'approved' ? 'approved' : 'submitted';

        $rows = WorkConfirmation::where('status', $status)
            ->when($this->allowedBranches() !== null, fn ($q) => $q->whereHas('shift', fn ($s) => $s->whereIn('branch_id', $this->allowedBranches())))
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
     * Makes the hours count: WorkLog (pay, client billing), the proof, the assignment turns "completed" and the
     * confirmation is approved. Used by approve() and by enter(). Returns the net hours.
     */
    private function finalize(WorkConfirmation $confirmation, Carbon $start, Carbon $end, int $break, ?string $note, int $reviewerId): float
    {
        $assignment = $confirmation->assignment;
        $shift = $assignment->shift;
        $hours = WorkConfirmation::hoursBetween($start, $end, $break);

        DB::transaction(function () use ($confirmation, $assignment, $shift, $start, $end, $break, $hours, $note, $reviewerId) {
            $baseAmount = $shift->rate_type === 'hourly'
                ? round($hours * $this->hourlyRateFor($assignment), 2)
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
                'reviewed_by' => $reviewerId,
                'reviewed_at' => now(),
                'admin_note' => $note,
            ]);
        });

        return $hours;
    }

    /**
     * Confirmed shifts that have started but where the worker has handed in nothing — the company can enter
     * the hours for them (see enter()).
     */
    public function missing(Request $request)
    {
        $assignments = Assignment::where('status', 'confirmed')
            ->whereDoesntHave('shift', fn ($q) => $q->where('status', 'cancelled'))
            ->whereHas('shift', fn ($q) => $q->where('starts_at', '<=', now()))
            ->whereNotIn('id', WorkConfirmation::select('assignment_id'))
            ->when($this->allowedBranches() !== null, fn ($q) => $q->whereHas('shift', fn ($s) => $s->whereIn('branch_id', $this->allowedBranches())))
            ->with(['worker', 'shift.event'])
            ->get()
            ->sortByDesc(fn ($a) => $a->shift->starts_at)
            ->take(200);

        return $this->success($assignments->map(fn ($a) => [
            'assignment_id' => $a->id,
            'worker_id' => $a->worker_id,
            'worker_name' => $a->worker?->name,
            'event_title' => $a->shift->event?->title,
            'shift_title' => $a->shift->title,
            'scheduled_starts_at' => $a->shift->starts_at,
            'scheduled_ends_at' => $a->shift->ends_at,
        ])->values());
    }

    /**
     * The company enters the hours itself for a worker who did not hand them in, and approves them in one go
     * (started_at / ended_at / break_minutes, optional admin_note). The worker then sees them as approved.
     */
    public function enter(Request $request, Assignment $assignment)
    {
        $this->guardBranch($assignment->shift?->branch_id);

        if ($assignment->status !== 'confirmed') {
            return $this->error('Only a confirmed shift can get hours.', 422);
        }
        if (WorkConfirmation::where('assignment_id', $assignment->id)->exists()) {
            return $this->error('Hours were already handed in for this shift — approve them instead.', 422);
        }
        if ($assignment->shift->starts_at->isFuture()) {
            return $this->error('This shift has not started yet.', 422);
        }

        $data = $request->validate([
            'started_at' => ['required', 'date'],
            'ended_at' => ['required', 'date', 'after:started_at'],
            'break_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'admin_note' => ['nullable', 'string', 'max:1000'],
        ]);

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
            'status' => 'submitted',
        ]);

        $hours = $this->finalize(
            $confirmation, $start, $end, $break,
            filled($data['admin_note'] ?? null) ? $data['admin_note'] : 'Hours entered by the company.',
            $request->user()->id,
        );

        return $this->success(['id' => $confirmation->id, 'hours' => $hours], 'Hours entered and approved', 201);
    }

    /**
     * Corrects hours that were already approved (start / end / break, optional admin_note). The WorkLog follows —
     * the worker's pay with the same hourly rate as before — and so does the client's pending bill. Refused once the
     * client's bill for these hours is paid.
     */
    public function correct(Request $request, WorkConfirmation $confirmation)
    {
        $this->guardBranch($confirmation->shift?->branch_id);

        if (! $confirmation->isApproved()) {
            return $this->error('Only approved hours can be corrected here — approve them first.', 422);
        }

        $data = $request->validate([
            'started_at' => ['required', 'date'],
            'ended_at' => ['required', 'date', 'after:started_at'],
            'break_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'admin_note' => ['nullable', 'string', 'max:1000'],
        ]);

        $start = Carbon::parse($data['started_at']);
        $end = Carbon::parse($data['ended_at']);
        $break = (int) ($data['break_minutes'] ?? 0);

        if ($problem = $this->hoursProblem($start, $end, $break)) {
            return $this->error($problem, 422);
        }

        $log = WorkLog::where('assignment_id', $confirmation->assignment_id)->first();

        if ($log && $this->clientAlreadyPaid($log)) {
            return $this->error('The client already paid the bill for these hours — they can no longer be changed here.', 422);
        }

        $hours = WorkConfirmation::hoursBetween($start, $end, $break);

        DB::transaction(function () use ($confirmation, $log, $start, $end, $break, $hours, $data, $request) {
            if ($log) {
                $shift = $confirmation->shift;
                $base = (float) $log->base_amount;
                // A fixed part set by hand (or the fixed amount of a fixed shift) stays as it is; only the hourly part follows the hours.
                $fixedPart = $log->fixed_part !== null ? (float) $log->fixed_part : ($shift->rate_type === 'fixed' ? $base : 0.0);
                $hourlyPart = max(0.0, $base - $fixedPart);

                if ($log->fixed_part === null && $shift->rate_type === 'fixed') {
                    $rate = 0.0;
                } elseif ((float) $log->hours_worked > 0 && $hourlyPart > 0) {
                    // Same hourly rate as when it was approved — a later change of the shift's rate must not change old pay.
                    $rate = $hourlyPart / (float) $log->hours_worked;
                } else {
                    $rate = $log->fixed_part !== null ? 0.0 : $this->hourlyRateFor($confirmation->assignment);
                }

                $base = round($hours * $rate, 2) + $fixedPart;

                $log->update([
                    'hours_worked' => $hours,
                    'base_amount' => $base,
                    'total_amount' => $base + (float) $log->transport_amount + (float) WorkLogCost::where('work_log_id', $log->id)->sum('amount'),
                    'work_date' => $start->toDateString(),
                ]);
            }

            $confirmation->update([
                'started_at' => $start,
                'ended_at' => $end,
                'break_minutes' => $break,
                'admin_note' => $data['admin_note'] ?? null,
                'reviewed_by' => $request->user()->id,
            ]);
        });

        return $this->success(['id' => $confirmation->id, 'hours' => $hours], 'Hours corrected');
    }

    /** The pay per hour of this worker's role on the shift (the position's own rate), else the shift's rate. */
    private function hourlyRateFor(Assignment $assignment): float
    {
        return (float) ($assignment->position?->hourly_rate ?? $assignment->shift->hourly_rate ?? 0);
    }

    /** The Transaction module keeps the client's bill; Payment only peeks at it, and only when it exists. */
    private function clientAlreadyPaid(WorkLog $log): bool
    {
        if (! Schema::hasTable('transactions') || ! Schema::hasColumn('transactions', 'work_log_id')) {
            return false;
        }

        return DB::table('transactions')->where('work_log_id', $log->id)->where('status', 'paid')->exists();
    }

    /**
     * Approves the hours, optionally corrected (started_at / ended_at / break_minutes). This is the
     * moment the shift counts as worked: WorkLog (pay, client billing), the proof, and the
     * assignment turns "completed". Once approved it is final.
     */
    public function approve(Request $request, WorkConfirmation $confirmation)
    {
        $this->guardBranch($confirmation->shift?->branch_id);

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

        $hours = $this->finalize($confirmation, $start, $end, $break, $data['admin_note'] ?? null, $request->user()->id);

        return $this->success(['id' => $confirmation->id, 'hours' => $hours], 'Approved');
    }
}
