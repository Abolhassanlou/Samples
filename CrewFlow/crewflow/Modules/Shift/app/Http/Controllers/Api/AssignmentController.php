<?php

namespace Modules\Shift\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Core\Traits\ApiResponse;
use Modules\Employee\Models\CompanyWorker;
use Modules\Employee\Models\Worker as EmployeeWorker;
use Modules\Shift\Http\Resources\AssignmentResource;
use Modules\Shift\Models\Assignment;
use Modules\Shift\Models\Event;
use Modules\Shift\Models\Shift;
use Modules\Shift\Models\ShiftInterest;
use Modules\Shift\Models\ShiftPosition;
use Modules\Shift\Services\ShiftCandidates;
use Modules\Shift\Services\ShiftNotifier;
use Modules\Shift\Services\WorkerEligibility;

class AssignmentController extends Controller
{
    use ApiResponse;

    public function index(Shift $shift)
    {
        $assignments = $shift->assignments()->with(['worker', 'position.role'])->get();
        $assignments->each(fn ($a) => $a->setRelation('shift', $shift));

        return $this->success(AssignmentResource::collection($assignments));
    }

    /**
     * The "Find workers" list for a shift: every worker who could be assigned,
     * how well they fit (qualifications, availability across the shift's hours,
     * clashes with other bookings) and best matches first. See ShiftCandidates.
     * Requires shifts.dispatch (route-level), like assigning itself.
     */
    public function candidates(Shift $shift)
    {
        return $this->success(ShiftCandidates::for($shift));
    }

    /**
     * A worker's own assignments across every shift — what the Jobs tab
     * uses to show "your upcoming work" alongside the browsable list of
     * open shifts. Self-scoped, no permission required beyond being
     * authenticated (this is never someone else's data). Shift is eager-
     * loaded (with its own event) since the frontend needs title/dates/
     * location to actually display anything useful, not just an id.
     */
    public function mine(Request $request)
    {
        $assignments = Assignment::where('worker_id', $request->user()->id)
            // 'completed' stays on the list: the worker's finished jobs (with a work confirmation handed in) are still theirs.
            ->whereIn('status', ['pending_worker_confirmation', 'confirmed', 'completed'])
            ->with(['shift.event', 'position.role'])
            // So the worker's app can show "cancellation requested" instead of offering the button again.
            ->withExists(['cancellationRequests as cancellation_requested' => fn ($q) => $q->where('status', 'pending')])
            ->orderBy('assigned_at', 'desc')
            ->get();

        return $this->success(AssignmentResource::collection($assignments));
    }

    /**
     * This is the endpoint that answers "can a Company Admin/Dispatcher
     * assign work to a worker" — yes: requires shifts.dispatch (route-level).
     * A worker doesn't need to have expressed interest first — a dispatcher
     * can assign directly — but if a pending interest exists, it's marked
     * "converted" so it stops showing up as still-pending.
     *
     * If the Shift has role-specific positions (see ShiftPosition), the
     * request must say which one this assignment fills. If it doesn't
     * have any positions, works exactly as before (plain headcount).
     */
    public function store(Request $request, Shift $shift)
    {
        $data = $request->validate([
            'worker_id' => ['required', 'integer', 'exists:users,id'],
            'shift_position_id' => ['nullable', 'integer', 'exists:shift_positions,id'],
            'transport_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        if ($shift->event?->visibility === Event::DRAFT) {
            return $this->error('This shift belongs to a draft event — publish the event first (privately, to assign the people you pick, or publicly), then assign.', 422);
        }

        if (! WorkerEligibility::isAssignable($data['worker_id'])) {
            return $this->error('This worker is not currently eligible for assignment — check their status, work authorization, and whether they have an active contract.', 422);
        }

        $position = null;

        if ($shift->hasPositions()) {
            if (empty($data['shift_position_id'])) {
                return $this->error('This shift has specific roles — shift_position_id is required.', 422);
            }

            $position = ShiftPosition::where('id', $data['shift_position_id'])->where('shift_id', $shift->id)->first();

            if (! $position) {
                return $this->error('That position does not belong to this shift.', 422);
            }

            if ($position->isFull()) {
                return $this->error('This position is already full.', 422);
            }
        } elseif ($shift->isFull()) {
            return $this->error('This shift already has enough confirmed workers.', 422);
        }

        // A `strict` shift holds assignments to its own requirements, the same way
        // it already hides itself from workers who lack them. `warn` and `override`
        // are the deliberate ways around that (see Shift::qualification_policy).
        if ($shift->qualification_policy === 'strict') {
            $missing = ShiftCandidates::missingQualifications($shift, $data['worker_id'], $position);

            if ($missing) {
                return $this->error(
                    'This worker is missing a qualification this shift requires ('.implode(', ', $missing).'). '
                    .'Set the shift\'s qualification policy to Warn or Override to assign them anyway.',
                    422
                );
            }
        }

        $existing = Assignment::where('shift_id', $shift->id)
            ->where('worker_id', $data['worker_id'])
            ->whereIn('status', ['pending_worker_confirmation', 'confirmed'])
            ->first();

        if ($existing) {
            return $this->error('This worker is already assigned to this shift.', 422);
        }

        // One row per (shift, worker) — the table is unique on that pair — and
        // removing someone only marks the row `cancelled`. So putting the same
        // worker back on the shift revives that row instead of inserting a
        // duplicate (which the unique key rejects).
        $assignment = Assignment::updateOrCreate(
            ['shift_id' => $shift->id, 'worker_id' => $data['worker_id']],
            [
                'shift_position_id' => $position?->id,
                'assigned_by' => $request->user()->id,
                'assigned_at' => now(),
                'transport_amount' => $data['transport_amount'] ?? null,
                'status' => 'pending_worker_confirmation',
                'confirmed_at' => null,
                'change_note' => null,
            ]
        );

        ShiftInterest::where('shift_id', $shift->id)
            ->where('worker_id', $data['worker_id'])
            ->where('status', 'pending')
            ->update(['status' => 'converted']);

        $shift->syncStatus();

        // A revived row may carry reminders from the earlier stint.
        $assignment->reminders()->delete();
        app(ShiftNotifier::class)->assigned($assignment);

        if ($shift->event_id && $shift->event?->requires_contract) {
            $this->ensureAssignmentNotice($shift->event, $data['worker_id']);
        }

        return $this->success(new AssignmentResource($assignment->load('position.role')), 'Worker assigned', 201);
    }

    /**
     * The Employee module's per-placement Überlassungsmitteilung — auto-
     * created (once per worker per event, never duplicated) whenever a
     * worker is assigned to a Shift under an Event with
     * requires_contract=true. This does NOT gate the assignment itself
     * (WorkerEligibility, checked above, already required an active
     * *general* contract before we even got here) — it's an additional
     * per-event document the worker signs separately. Starts with no
     * file attached; an admin/dispatcher should attach the actual
     * notification document shortly after, before expecting a signature.
     * See the Employee module's README for the full rationale.
     */
    private function ensureAssignmentNotice(Event $event, int $workerId): void
    {
        $worker = EmployeeWorker::firstOrCreate(['user_id' => $workerId]);
        $companyWorker = CompanyWorker::firstOrCreate(['worker_id' => $worker->id]);

        $companyWorker->contracts()->firstOrCreate(
            ['event_id' => $event->id, 'contract_type' => 'assignment_notice'],
            [
                'work_time_model' => 'casual',
                'start_date' => $event->starts_at->toDateString(),
                'end_date' => $event->ends_at->toDateString(),
                'status' => 'pending_signature',
            ]
        );
    }

    /**
     * The worker's own final confirmation of an assignment made for them.
     */
    public function confirm(Request $request, Assignment $assignment)
    {
        if ($assignment->worker_id !== $request->user()->id) {
            return $this->error('You can only confirm your own assignments.', 403);
        }

        if ($assignment->status !== 'pending_worker_confirmation') {
            return $this->error('This assignment is not awaiting confirmation.', 422);
        }

        // change_note (if set by a shift edit that required
        // re-confirmation — see ShiftController::update()) is cleared
        // here too, so it doesn't linger and show stale "what changed"
        // info once the worker has actually looked and re-confirmed.
        $assignment->update(['status' => 'confirmed', 'confirmed_at' => now(), 'change_note' => null]);

        $assignment->shift->syncStatus();
        app(ShiftNotifier::class)->confirmed($assignment);

        // The worker can only be in one place: whatever else they asked for or were offered at the
        // same time is dropped now that they have said yes to this one.
        $released = $this->releaseOverlapping($assignment);

        $message = $released ? "Assignment confirmed — {$released} overlapping request".($released === 1 ? '' : 's').' withdrawn' : 'Assignment confirmed';

        return $this->success(new AssignmentResource($assignment), $message);
    }

    /**
     * After a worker confirms a shift: their other interests (pending or waitlisted) and assignments still
     * waiting for their confirmation on shifts that overlap in time are withdrawn / cancelled. Shifts at
     * other hours the same day are not touched, and neither are assignments they already confirmed.
     * No email goes out — the worker did this themselves by confirming.
     *
     * @return int how many requests were released
     */
    private function releaseOverlapping(Assignment $confirmed): int
    {
        $shift = $confirmed->shift;
        if (! $shift || ! $shift->starts_at || ! $shift->ends_at) {
            return 0;
        }

        $overlapping = fn ($q) => $q->where('id', '!=', $shift->id)
            ->where('starts_at', '<', $shift->ends_at)
            ->where('ends_at', '>', $shift->starts_at);

        $count = 0;

        ShiftInterest::where('worker_id', $confirmed->worker_id)
            ->whereIn('status', ['pending', 'waitlisted'])
            ->whereHas('shift', $overlapping)
            ->get()
            ->each(function (ShiftInterest $interest) use (&$count) {
                $interest->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
                $count++;
            });

        Assignment::where('worker_id', $confirmed->worker_id)
            ->where('id', '!=', $confirmed->id)
            ->where('status', 'pending_worker_confirmation')
            ->whereHas('shift', $overlapping)
            ->with('shift')
            ->get()
            ->each(function (Assignment $other) use (&$count) {
                $other->update(['status' => 'cancelled']);
                $other->shift->syncStatus(); // back to open if nobody else is on it
                $count++;
            });

        return $count;
    }

    /**
     * A dispatcher/admin removing an assignment directly — independent
     * of the worker-initiated cancellation-request flow (see
     * CancellationRequestController), which needs separate approval.
     * This is immediate, no approval step, since the dispatcher is the
     * one doing it. Soft — sets status to "cancelled" rather than a
     * real row delete, so it stays visible in history (matches the
     * "cancelled" value Assignment.status already supports). If the
     * shift had been marked "filled", it reopens.
     */
    public function destroy(Request $request, Assignment $assignment)
    {
        if (! in_array($assignment->status, ['pending_worker_confirmation', 'confirmed'])) {
            return $this->error('This assignment is not currently active.', 422);
        }

        $assignment->update(['status' => 'cancelled']);

        // Re-derive the shift's status: back to open if nobody active is
        // left, awaiting_confirmation / partially_filled otherwise.
        $assignment->shift->syncStatus();
        app(ShiftNotifier::class)->removed($assignment);

        return $this->success(null, 'Assignment cancelled');
    }
}
