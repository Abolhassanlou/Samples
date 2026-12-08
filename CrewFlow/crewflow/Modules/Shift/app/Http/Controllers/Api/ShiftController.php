<?php

namespace Modules\Shift\Http\Controllers\Api;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Core\Traits\ApiResponse;
use Modules\Organization\Services\BranchAccessService;
use Modules\Shift\Http\Requests\ShiftRequest;
use Modules\Shift\Http\Resources\ShiftResource;
use Modules\Shift\Models\Shift;
use Modules\Shift\Services\ShiftNotifier;
use Modules\Shift\Services\ShiftVisibility;

/**
 * Authorization for every mutating action here is handled entirely at
 * the route level (permission:shifts.create in routes/api.php).
 *
 * Viewing: a Dispatcher/Admin (shifts.dispatch) always sees every shift,
 * unfiltered — they need full visibility to manage. A plain Worker only
 * sees shifts they have both ACCESS to (their own branch, or an Event
 * they've been explicitly activated for) AND every required qualification
 * for (see ShiftVisibility for the full rule). Hidden, not just disabled.
 */
class ShiftController extends Controller
{
    use ApiResponse;

    public function index(Request $request)
    {
        $query = Shift::with([
            'event',
            'role',
            'positions.role',
            'positions.requiredQualifications.qualification',
            'confirmedAssignments.worker',
        ])->withCount('pendingInterests as applicants_count')->orderByDesc('starts_at');

        if (! $request->user()->can('shifts.dispatch')) {
            $query = ShiftVisibility::scopeFor($query, $request->user());
            // A worker browsing for open work shouldn't see cancelled,
            // in-progress, or completed shifts — but "partially_filled"
            // (some spots taken, more still open) must stay visible
            // alongside "open", or a shift vanishes from the browsable
            // list the moment even one worker is confirmed, even with
            // quantity_needed > 1 still leaving room. A dispatcher/admin
            // still sees every status (they need to manage shifts
            // regardless of where they're at).
            $query->whereIn('status', ['open', 'awaiting_confirmation', 'partially_filled']);
        }

        // Restricted to some branches: only the shifts of those branches.
        $allowedBranches = BranchAccessService::make()->allowedFor($request->user());
        if ($allowedBranches !== null) {
            $query->whereIn('branch_id', $allowedBranches);
        }

        return $this->success(ShiftResource::collection($query->get()));
    }

    public function store(ShiftRequest $request)
    {
        abort_unless(BranchAccessService::make()->canAccess($request->user(), $request->validated('branch_id')), 403, 'This branch is not one of yours.');

        $shift = Shift::create([
            ...$request->validated(),
            'created_by' => $request->user()->id,
            'status' => 'open',
            'location_type' => $request->validated('location_type', 'on_site'),
            'quantity_needed' => $request->validated('quantity_needed', 1),
            'rate_type' => $request->validated('rate_type', 'hourly'),
            'qualification_policy' => $request->validated('qualification_policy', 'strict'),
            'staffing_mode' => $request->validated('staffing_mode', 'open'),
        ]);

        return $this->success(new ShiftResource($shift), 'Shift created', 201);
    }

    /**
     * A worker hitting this directly for a shift outside their visibility
     * gets a 404, not a 403 — consistent with "hidden", not "disabled".
     */
    public function show(Request $request, Shift $shift)
    {
        if (! $request->user()->can('shifts.dispatch')) {
            $visible = ShiftVisibility::scopeFor(Shift::where('id', $shift->id), $request->user())->exists();
            abort_unless($visible, 404);
        } else {
            abort_unless(BranchAccessService::make()->canAccess($request->user(), $shift->branch_id), 404);
        }

        return $this->success(new ShiftResource($shift->load(['event', 'positions.role', 'positions.requiredQualifications.qualification', 'confirmedAssignments.worker'])));
    }

    public function update(ShiftRequest $request, Shift $shift)
    {
        $branches = BranchAccessService::make();
        abort_unless($branches->canAccess($request->user(), $shift->branch_id), 404);
        abort_unless($branches->canAccess($request->user(), $request->validated('branch_id', $shift->branch_id)), 403, 'This branch is not one of yours.');

        $this->applyChanges($shift, $request->validated());

        return $this->success(new ShiftResource($shift), 'Shift updated');
    }

    /**
     * Everything an edit of a shift does — the update itself, resetting confirmations
     * when time or place moved, re-syncing the staffing status and telling the workers.
     * Public because an event edits its shifts through exactly the same path
     * (EventController), so a moved location or a cancelled event behaves like the
     * same change made shift by shift.
     */
    public function applyChanges(Shift $shift, array $data): Shift
    {
        // Captured BEFORE $shift->update() overwrites them — needed to
        // build a human-readable diff afterward.
        $oldStartsAt = $shift->starts_at;
        $oldEndsAt = $shift->ends_at;
        $oldLocation = $shift->location_address;
        $oldStatus = $shift->status;
        $changeNote = null;

        // Date fields need real datetime comparison, not string
        // comparison — the incoming value ("2026-09-15T20:00" from an
        // HTML datetime-local input, say) and the stored Carbon value's
        // string form ("2026-09-15 20:00:00") never match byte-for-byte
        // even when they're the exact same moment, which would falsely
        // trigger a reconfirmation reset on every edit, not just ones
        // that actually change the time.
        $timeChanged = false;
        foreach (['starts_at', 'ends_at'] as $field) {
            if (array_key_exists($field, $data) && ! Carbon::parse($data[$field])->equalTo($shift->{$field})) {
                $timeChanged = true;
                break;
            }
        }
        $locationChanged = array_key_exists('location_address', $data) && $data['location_address'] !== $oldLocation;

        // Where everybody meets / the online link: what the worker confirmed included these too.
        $oldMeetingAt = $shift->meeting_at;
        $oldMeetingAddress = $shift->meeting_address;
        $oldType = $shift->location_type;
        $oldLink = $shift->online_link;
        $oldInstructions = $shift->online_instructions;

        // The day moved: the meeting time of a meeting point moves with it.
        if ($timeChanged && ! array_key_exists('meeting_at', $data) && $shift->event?->location_type === 'meeting_point') {
            $data['meeting_at'] = $shift->event->meetingAt($data['starts_at'] ?? $shift->starts_at);
        }

        $sameMoment = fn ($a, $b) => ($a === null && $b === null) || ($a !== null && $b !== null && Carbon::parse($a)->equalTo($b));
        $meetingChanged = (array_key_exists('meeting_at', $data) && ! $sameMoment($data['meeting_at'], $oldMeetingAt))
            || (array_key_exists('meeting_address', $data) && $data['meeting_address'] !== $oldMeetingAddress);
        $typeChanged = array_key_exists('location_type', $data) && $data['location_type'] !== $oldType;
        $linkChanged = (array_key_exists('online_link', $data) && $data['online_link'] !== $oldLink)
            || (array_key_exists('online_instructions', $data) && $data['online_instructions'] !== $oldInstructions);

        $shift->update($data);

        // If the timing or location actually changed, any worker who
        // had already confirmed no longer has a guarantee the shift
        // still fits their schedule — reset their confirmation back to
        // pending_worker_confirmation so they have to look at the new
        // details and confirm again, rather than silently staying
        // "confirmed" for a shift that's moved. Only timing/location
        // trigger this — an edited description or contact name doesn't.
        // change_note is set to a plain-language summary of exactly
        // what changed, so the worker isn't left guessing why they're
        // suddenly being asked to confirm again — see
        // AssignmentResource and the worker-portal Jobs tab, which
        // surfaces this prominently.
        $mustReconfirm = $timeChanged || $locationChanged || $meetingChanged || $typeChanged;

        if ($mustReconfirm || $linkChanged) {
            $changeNote = trim($this->buildChangeNote($timeChanged, $locationChanged, $oldStartsAt, $oldEndsAt, $shift->starts_at, $shift->ends_at, $oldLocation, $shift->location_address)
                .' '.$this->buildPlaceNote($shift, $meetingChanged, $typeChanged, $linkChanged));
        }

        if ($mustReconfirm) {

            $shift->assignments()
                ->where('status', 'confirmed')
                ->update(['status' => 'pending_worker_confirmation', 'confirmed_at' => null, 'change_note' => $changeNote]);

        }

        // "Enable" after "Disable", a time change that reset confirmations, a
        // headcount edit — whatever happened, the staffing status follows
        // the live assignments (no-op for in-progress/completed/cancelled).
        $shift->refresh()->syncStatus();

        $this->notifyWorkers($shift, $oldStatus, $mustReconfirm || $linkChanged, $changeNote, $timeChanged);

        return $shift;
    }

    /**
     * Tell the assigned workers what just happened to their shift: it was
     * cancelled, or its time/place changed (and any reminder already sent is
     * forgotten so the reminders fire again for the new time).
     */
    private function notifyWorkers(Shift $shift, string $oldStatus, bool $detailsChanged, ?string $changeNote, bool $timeChanged): void
    {
        $notifier = app(ShiftNotifier::class);
        $cancelledNow = $oldStatus !== 'cancelled' && $shift->status === 'cancelled';

        if (! $cancelledNow && ! $detailsChanged) {
            return;
        }

        $assignments = $notifier->activeAssignments($shift)->each->setRelation('shift', $shift);

        if ($timeChanged) {
            \Modules\Shift\Models\ShiftReminder::whereIn('assignment_id', $assignments->pluck('id'))->delete();
        }

        foreach ($assignments as $assignment) {
            $cancelledNow ? $notifier->cancelled($assignment) : $notifier->changed($assignment, $changeNote);
        }
    }

    /** The meeting point / kind of place / online link part of the note shown to the worker. */
    private function buildPlaceNote(Shift $shift, bool $meetingChanged, bool $typeChanged, bool $linkChanged): string
    {
        $parts = [];

        if ($typeChanged) {
            $parts[] = 'How you take part changed: '.match ($shift->location_type) {
                'online' => 'it is now online.',
                'meeting_point' => 'everybody now meets first.',
                default => 'you now go to the address yourself.',
            };
        }

        if ($meetingChanged && $shift->location_type === 'meeting_point') {
            $when = $shift->meeting_at ? $shift->meeting_at->format('D, M j, g:i A') : 'a time to be told';
            $parts[] = "Meeting point: {$shift->meeting_address} at {$when}.";
        }

        if ($linkChanged) {
            $parts[] = 'The online link or its instructions changed.';
        }

        return implode(' ', $parts);
    }

    private function buildChangeNote(bool $timeChanged, bool $locationChanged, $oldStart, $oldEnd, $newStart, $newEnd, ?string $oldLocation, ?string $newLocation): string
    {
        $parts = [];

        if ($timeChanged) {
            $fmt = fn ($d) => $d->format('D, M j, g:i A');
            $parts[] = "Time changed from {$fmt($oldStart)}–{$fmt($oldEnd)} to {$fmt($newStart)}–{$fmt($newEnd)}.";
        }

        if ($locationChanged) {
            $from = $oldLocation ?: 'not set';
            $to = $newLocation ?: 'not set';
            $parts[] = "Location changed from \"{$from}\" to \"{$to}\".";
        }

        return implode(' ', $parts);
    }

    /**
     * A real, permanent delete — distinct from setting status to
     * "cancelled" (via update()), which keeps the shift and its full
     * interest/assignment history intact, just marked as not happening.
     * This actually removes the row, and — since positions,
     * qualifications, interests, and assignments all cascadeOnDelete()
     * off shift_id — everything tied to it too. There is no undo.
     * Prefer cancelling unless this was a genuine mistake with no
     * history worth keeping.
     */
    public function destroy(Shift $shift)
    {
        abort_unless(BranchAccessService::make()->canAccess(request()->user(), $shift->branch_id), 404);

        // Who to tell has to be read before the cascade removes the rows. A
        // shift that was already cancelled or is over needs no more mail.
        $notifier = app(ShiftNotifier::class);
        $assignments = in_array($shift->status, ['cancelled', 'completed'], true) || $shift->ends_at->isPast()
            ? collect()
            : $notifier->activeAssignments($shift)->each->setRelation('shift', $shift);

        $shift->delete();

        $assignments->each(fn ($assignment) => $notifier->deleted($assignment));

        return $this->success(null, 'Shift deleted');
    }
}
