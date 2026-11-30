<?php

namespace Modules\Shift\Services;

use Modules\Employee\Models\Worker;
use Modules\Employee\Services\AvailabilityIntervals;
use Modules\Shift\Models\Assignment;
use Modules\Shift\Models\Shift;
use Modules\Shift\Models\ShiftPosition;

/**
 * "Who could I put on this shift?" — what a dispatcher sees when they fill a
 * shift by hand (`staffing_mode = assign`), or want to top one up. For every
 * worker who is allowed to be assigned at all (WorkerEligibility — the very
 * rule the Assign button enforces) it works out, for THIS shift:
 *
 * - qualified: holds every qualification the shift (or, with positions, at
 *   least one position) requires, and what is missing if not;
 * - availability: how much of the shift's time the worker has offered, as
 *   `full` / `partial` / `none`, and which stretches. Weekly-template rows and
 *   dated rows both count, the same union the Workers directory uses for its
 *   "available at" filter;
 * - conflict: another live assignment (waiting for confirmation, or confirmed)
 *   on a shift that overlaps this one;
 * - status: already assigned / awaiting confirmation / has applied.
 *
 * `match` sorts them for the screen: best (qualified, free the whole time, no
 * clash) → partial → unavailable (nothing offered, or clashing) → unqualified.
 * Workers in the first three can all be assigned; an unqualified one can't on a
 * `strict` shift, but can on `warn` / `override`, so `can_assign` says so
 * explicitly rather than leaving the screen to work it out.
 *
 * Times are compared as stored, wall-clock — same as ReservedTimes.
 */
class ShiftCandidates
{
    public static function for(Shift $shift): array
    {
        $segments = self::segments($shift);
        $sets = self::requirementSets($shift);

        $firstDate = $segments[0]['date'] ?? $shift->starts_at->toDateString();
        $lastDate = $segments[count($segments) - 1]['date'] ?? $firstDate;

        $workers = Worker::with([
            'user',
            'companyWorker.homeBranch',
            'companyWorker.contracts',
            'qualifications.qualification',
            'availability' => fn ($a) => $a->where(
                fn ($w) => $w->whereNull('date')->orWhereBetween('date', [$firstDate, $lastDate])
            ),
        ])->get();

        [$eligible, $others] = $workers->partition(fn (Worker $w) => WorkerEligibility::isAssignableWorker($w));

        $userIds = $eligible->pluck('user_id');

        $onThisShift = $shift->assignments()
            ->whereIn('status', ['pending_worker_confirmation', 'confirmed'])
            ->pluck('status', 'worker_id');

        $applied = $shift->interests()
            ->whereIn('status', ['pending', 'waitlisted'])
            ->pluck('worker_id')
            ->flip();

        // Other live bookings that overlap this shift, one query for everybody.
        $clashes = Assignment::whereIn('worker_id', $userIds)
            ->whereIn('status', ['pending_worker_confirmation', 'confirmed'])
            ->where('shift_id', '!=', $shift->id)
            ->whereHas('shift', fn ($q) => $q
                ->where('status', '!=', 'cancelled')
                ->where('starts_at', '<', $shift->ends_at)
                ->where('ends_at', '>', $shift->starts_at))
            ->with('shift')
            ->get()
            ->groupBy('worker_id');

        $required = collect($sets)->flatMap(fn ($set) => $set)->unique()->values()->all();

        $candidates = $eligible->map(function (Worker $worker) use ($shift, $segments, $sets, $onThisShift, $applied, $clashes) {
            // Judged on the day the shift starts — a licence that has lapsed by then
            // doesn't count, even if it is still valid today.
            $valid = $worker->qualifications->filter(fn ($q) => $q->isValidOn($shift->starts_at));
            $held = $valid->pluck('qualification_id')->all();
            $missing = self::fewestMissing($sets, $held);
            $qualified = count($missing) === 0;

            $coverage = self::coverage($worker, $segments);
            $availability = $coverage['covered'] === 0
                ? 'none'
                : ($coverage['covered'] >= $coverage['required'] ? 'full' : 'partial');

            $clash = $clashes->get($worker->user_id)?->first();
            $conflict = $clash ? [
                'title' => $clash->shift->title,
                'starts_at' => $clash->shift->starts_at,
                'ends_at' => $clash->shift->ends_at,
            ] : null;

            $status = match ($onThisShift->get($worker->user_id)) {
                'confirmed' => 'assigned',
                'pending_worker_confirmation' => 'awaiting_confirmation',
                default => $applied->has($worker->user_id) ? 'applied' : null,
            };

            $strict = $shift->qualification_policy === 'strict';

            $match = match (true) {
                ! $qualified && $strict => 'unqualified',
                $conflict !== null, $availability === 'none' => 'unavailable',
                $availability === 'full' => 'best',
                default => 'partial',
            };

            $companyWorker = $worker->companyWorker;

            return [
                'user_id' => $worker->user_id,
                'name' => $worker->user->name,
                'number' => $companyWorker?->employee_number ?: $worker->user->personnel_number,
                'home_branch_id' => $companyWorker?->home_branch_id,
                'home_branch_name' => $companyWorker?->homeBranch?->name,
                'same_branch' => $companyWorker?->home_branch_id !== null && $companyWorker->home_branch_id === $shift->branch_id,
                'qualifications' => $valid->map(fn ($q) => $q->qualification?->name)->filter()->values(),
                'qualified' => $qualified,
                'missing_qualifications' => array_values($missing),
                'availability' => $availability,
                'covered_minutes' => $coverage['covered'],
                'required_minutes' => $coverage['required'],
                'free_ranges' => $coverage['free'],
                'conflict' => $conflict,
                'status' => $status,
                'match' => $match,
                'can_assign' => $status === null && ($qualified || ! $strict),
            ];
        });

        $order = ['best' => 0, 'partial' => 1, 'unavailable' => 2, 'unqualified' => 3];

        $sorted = $candidates
            ->sort(fn ($a, $b) => [$order[$a['match']], $a['status'] !== null, ! $a['same_branch'], mb_strtolower($a['name'])]
                <=> [$order[$b['match']], $b['status'] !== null, ! $b['same_branch'], mb_strtolower($b['name'])])
            ->values();

        return [
            'requirements' => $required,
            'candidates' => $sorted,
            'not_assignable_count' => $others->count(),
        ];
    }

    /**
     * The qualifications this worker lacks for a specific assignment — the
     * shift-wide requirements, or the chosen position's. Empty = fine.
     * AssignmentController::store uses it to hold a `strict` shift to its own
     * requirements.
     *
     * @return array<int, string> names
     */
    public static function missingQualifications(Shift $shift, int $workerId, ?ShiftPosition $position = null): array
    {
        $set = $position
            ? self::setOf($position->requiredQualifications()->with('qualification')->get())
            : self::setOf($shift->shiftLevelQualifications()->with('qualification')->get());

        $held = Worker::where('user_id', $workerId)->first()?->qualifications()->validOn($shift->starts_at)->pluck('qualification_id')->all() ?? [];

        return array_values(array_diff_key($set, array_flip($held)));
    }

    /**
     * One requirement set (qualification_id => name) when the shift has no
     * positions, otherwise one per position — a worker qualifies if they hold
     * every qualification in AT LEAST ONE set (the same rule as
     * ShiftVisibility).
     */
    private static function requirementSets(Shift $shift): array
    {
        $positions = $shift->positions()->with('requiredQualifications.qualification')->get();

        if ($positions->isEmpty()) {
            return [self::setOf($shift->shiftLevelQualifications()->with('qualification')->get())];
        }

        return $positions->map(fn ($p) => self::setOf($p->requiredQualifications))->all();
    }

    private static function setOf($requirements): array
    {
        return $requirements
            ->mapWithKeys(fn ($r) => [$r->qualification_id => $r->qualification?->name ?? "#{$r->qualification_id}"])
            ->all();
    }

    /** Of all the sets, the shortest list of what's missing (empty if any set is fully held). */
    private static function fewestMissing(array $sets, array $held): array
    {
        $best = null;

        foreach ($sets as $set) {
            $missing = array_diff_key($set, array_flip($held));

            if ($best === null || count($missing) < count($best)) {
                $best = $missing;
            }
        }

        return $best ?? [];
    }

    /**
     * One entry per calendar date the shift touches, in minutes since
     * midnight — a 22:00–02:00 shift is 22:00–24:00 on the first date and
     * 00:00–02:00 on the next (same split as ReservedTimes).
     */
    private static function segments(Shift $shift): array
    {
        $segments = [];

        for ($day = $shift->starts_at->copy()->startOfDay(); $day->lt($shift->ends_at); $day->addDay()) {
            $dayEnd = $day->copy()->addDay();
            $segStart = $shift->starts_at->gt($day) ? $shift->starts_at : $day;
            $segEnd = $shift->ends_at->lt($dayEnd) ? $shift->ends_at : $dayEnd;

            if ($segEnd->lte($segStart)) {
                continue;
            }

            $segments[] = [
                'date' => $day->toDateString(),
                'dow' => $day->dayOfWeek,
                'start' => $segStart->hour * 60 + $segStart->minute,
                'end' => $segEnd->eq($dayEnd) ? AvailabilityIntervals::END_OF_DAY : $segEnd->hour * 60 + $segEnd->minute,
            ];
        }

        return $segments;
    }

    /**
     * How many of the shift's minutes the worker has offered, and which
     * stretches. A dated row counts for its own date, a weekly-template row
     * for every date with that weekday.
     */
    private static function coverage(Worker $worker, array $segments): array
    {
        $required = 0;
        $covered = 0;
        $free = [];

        foreach ($segments as $segment) {
            $required += $segment['end'] - $segment['start'];

            $intervals = [];
            foreach ($worker->availability as $row) {
                $applies = $row->date
                    ? $row->date->toDateString() === $segment['date']
                    : (int) $row->day_of_week === $segment['dow'];

                if ($applies) {
                    $intervals[] = [
                        AvailabilityIntervals::toMinutes($row->start_time),
                        AvailabilityIntervals::toMinutes($row->end_time, true),
                    ];
                }
            }

            foreach (AvailabilityIntervals::merge($intervals) as [$start, $end]) {
                $from = max($start, $segment['start']);
                $to = min($end, $segment['end']);

                if ($to > $from) {
                    $covered += $to - $from;
                    $free[] = [
                        'date' => $segment['date'],
                        'start' => AvailabilityIntervals::format($from),
                        'end' => AvailabilityIntervals::format($to, true),
                    ];
                }
            }
        }

        return ['required' => $required, 'covered' => $covered, 'free' => $free];
    }
}
