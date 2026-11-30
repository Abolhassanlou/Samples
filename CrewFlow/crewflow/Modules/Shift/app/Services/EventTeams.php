<?php

namespace Modules\Shift\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Shift\Models\Assignment;
use Modules\Shift\Models\Event;
use Modules\Shift\Models\EventTeam;
use Modules\Shift\Models\EventTeamMember;

/**
 * Everything about Event teams in one place: who may be in a team (a worker
 * with an active assignment on a non-cancelled shift of that DAY), splitting
 * a day into teams of N, moving people, copying a layout to other days, and
 * the one payload the admin screen renders.
 *
 * A team member who loses their assignment (cancelled, shift moved or
 * deleted) is dropped by prune() — it runs from the Assignment observer and
 * before every read, so a team never lists someone who isn't working that day.
 */
class EventTeams
{
    public const ACTIVE = ['pending_worker_confirmation', 'confirmed'];

    /**
     * date (Y-m-d) => worker_id => ['id', 'name', 'status'] — everyone with an
     * active assignment on a live shift that starts that day. A worker with a
     * confirmed and a pending shift the same day counts as confirmed.
     */
    public function workersByDay(Event $event): array
    {
        $assignments = Assignment::whereIn('status', self::ACTIVE)
            ->whereHas('shift', fn ($q) => $q->where('event_id', $event->id)->where('status', '!=', 'cancelled'))
            ->with(['shift', 'worker'])
            ->get();

        $days = [];
        foreach ($assignments as $a) {
            $day = $a->shift->starts_at->toDateString();
            $existing = $days[$day][$a->worker_id] ?? null;
            if ($existing && $existing['status'] === 'confirmed') {
                continue;
            }
            $days[$day][$a->worker_id] = [
                'id' => $a->worker_id,
                'name' => $a->worker?->name ?? 'Worker #'.$a->worker_id,
                'status' => $a->status,
            ];
        }

        foreach ($days as $day => $workers) {
            uasort($workers, fn ($x, $y) => strcasecmp($x['name'], $y['name']));
            $days[$day] = $workers;
        }
        ksort($days);

        return $days;
    }

    /**
     * date (Y-m-d) => how many people the live shifts of that day ask for
     * (sum of "quantity needed"). This is the default size of a team: the
     * admin may always raise (or lower) it per team.
     */
    public function capacityByDay(Event $event): array
    {
        $days = [];
        $event->shifts()->where('status', '!=', 'cancelled')->get(['starts_at', 'quantity_needed'])
            ->each(function ($shift) use (&$days) {
                $day = $shift->starts_at->toDateString();
                $days[$day] = ($days[$day] ?? 0) + (int) $shift->quantity_needed;
            });

        return $days;
    }

    /** Drop team members who no longer work that day (and a leader who left). */
    public function prune(Event $event): void
    {
        $teams = $event->teams()->with('members')->get();
        if ($teams->isEmpty()) {
            return;
        }

        $byDay = $this->workersByDay($event);

        foreach ($teams as $team) {
            $day = $team->date->toDateString();
            foreach ($team->members as $member) {
                if (! isset($byDay[$day][$member->worker_id])) {
                    $member->delete();
                }
            }
            if ($team->leader_id && ! isset($byDay[$day][$team->leader_id])) {
                $team->update(['leader_id' => null]);
            }
        }
    }

    /** The whole picture, day by day — what GET /events/{event}/teams returns. */
    public function payload(Event $event): array
    {
        $this->prune($event);

        $byDay = $this->workersByDay($event);
        $capacity = $this->capacityByDay($event);
        $teams = $event->teams()->with(['members.worker'])->get();

        $teamsByDay = $teams->groupBy(fn ($t) => $t->date->toDateString());
        $dates = collect(array_keys($byDay))->merge($teamsByDay->keys())->merge(array_keys($capacity))->unique()->sort()->values();

        $days = [];
        foreach ($dates as $date) {
            $dayTeams = ($teamsByDay[$date] ?? collect())->values();
            $teamOf = [];
            foreach ($dayTeams as $team) {
                foreach ($team->members as $m) {
                    $teamOf[$m->worker_id] = $team->id;
                }
            }

            $days[] = [
                'date' => $date,
                'shift_capacity' => $capacity[$date] ?? 0,
                'workers' => collect($byDay[$date] ?? [])->map(fn ($w) => $w + ['team_id' => $teamOf[$w['id']] ?? null])->values()->all(),
                'teams' => $dayTeams->map(fn ($t) => $this->present($t))->all(),
            ];
        }

        return ['days' => $days];
    }

    public function present(EventTeam $team): array
    {
        $team->loadMissing('members.worker');

        return [
            'id' => $team->id,
            'event_id' => $team->event_id,
            'date' => $team->date->toDateString(),
            'name' => $team->name,
            'capacity' => $team->capacity,
            'leader_id' => $team->leader_id,
            'note' => $team->note,
            'chat_conversation_id' => $team->chat_conversation_id,
            'chat_purged_at' => $team->chat_purged_at ? (string) $team->chat_purged_at : null,
            'members' => $team->members
                ->map(fn ($m) => ['id' => $m->worker_id, 'name' => $m->worker?->name ?? 'Worker #'.$m->worker_id])
                ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
                ->values()
                ->all(),
        ];
    }

    public function create(Event $event, string $date, array $attrs = []): EventTeam
    {
        $next = $event->teams()->whereDate('date', $date)->count() + 1;
        // No size given → as many seats as the day's shifts need.
        $default = ($this->capacityByDay($event)[$date] ?? 0) ?: null;

        return $event->teams()->create([
            'date' => $date,
            'name' => trim((string) ($attrs['name'] ?? '')) ?: 'Team '.$next,
            'capacity' => $attrs['capacity'] ?? $default,
            'note' => $attrs['note'] ?? null,
            'position' => $attrs['position'] ?? $next,
        ]);
    }

    /** Put a worker into a team — and out of any other team that day. */
    public function addMember(EventTeam $team, int $workerId): void
    {
        $event = $team->event;
        $day = $team->date->toDateString();
        $worker = $this->workersByDay($event)[$day][$workerId] ?? null;

        if (! $worker) {
            throw ValidationException::withMessages([
                'worker_id' => ['That worker has no active assignment on '.$day.', so they can\'t be in a team.'],
            ]);
        }

        if ($team->members()->where('worker_id', $workerId)->exists()) {
            return;
        }

        if ($team->capacity !== null && $team->members()->count() >= $team->capacity) {
            throw ValidationException::withMessages([
                'worker_id' => ["{$team->name} is full ({$team->capacity} of {$team->capacity}). Raise its capacity or pick another team."],
            ]);
        }

        DB::transaction(function () use ($team, $event, $day, $workerId) {
            $others = EventTeamMember::where('worker_id', $workerId)
                ->whereHas('team', fn ($q) => $q->where('event_id', $event->id)->whereDate('date', $day)->where('id', '!=', $team->id))
                ->with('team')
                ->get();

            foreach ($others as $old) {
                $this->forget($old);
            }

            $team->members()->create(['worker_id' => $workerId]);
        });
    }

    public function removeMember(EventTeam $team, int $workerId): void
    {
        $member = $team->members()->where('worker_id', $workerId)->first();
        if ($member) {
            $this->forget($member);
        }
    }

    /** Delete one membership, clearing the leader slot if it was theirs. */
    private function forget(EventTeamMember $member): void
    {
        $team = $member->team;
        $workerId = $member->worker_id;
        $member->delete();

        if ($team && (int) $team->leader_id === (int) $workerId) {
            $team->update(['leader_id' => null]);
        }
    }

    /**
     * Rebuild a day as teams of at most $size, as even as possible
     * (7 people, size 4 → 4 + 3). Replaces that day's current teams.
     *
     * @return int how many teams now exist
     */
    public function split(Event $event, string $date, int $size): int
    {
        $workers = array_values($this->workersByDay($event)[$date] ?? []);
        if (! $workers) {
            throw ValidationException::withMessages(['date' => ['Nobody is assigned on that day yet.']]);
        }

        return DB::transaction(function () use ($event, $date, $size, $workers) {
            $this->clearDay($event, $date);

            $count = (int) ceil(count($workers) / $size);
            $base = intdiv(count($workers), $count);
            $extra = count($workers) % $count;

            $offset = 0;
            for ($i = 0; $i < $count; $i++) {
                $take = $base + ($i < $extra ? 1 : 0);
                $team = $this->create($event, $date, ['capacity' => $size]);
                foreach (array_slice($workers, $offset, $take) as $w) {
                    $team->members()->create(['worker_id' => $w['id']]);
                }
                $offset += $take;
            }

            return $count;
        });
    }

    /**
     * Copy one day's team layout (names, capacity, notes, lead) onto other
     * days. Only people who are also assigned on the target day come along.
     */
    public function copyDay(Event $event, string $from, array $toDates): void
    {
        $source = $event->teams()->whereDate('date', $from)->with('members')->get();
        if ($source->isEmpty()) {
            throw ValidationException::withMessages(['from_date' => ['That day has no teams to copy.']]);
        }

        $byDay = $this->workersByDay($event);

        DB::transaction(function () use ($event, $source, $toDates, $byDay, $from) {
            foreach (array_unique($toDates) as $to) {
                if ($to === $from) {
                    continue;
                }
                $this->clearDay($event, $to);
                $available = $byDay[$to] ?? [];

                foreach ($source as $team) {
                    $copy = $this->create($event, $to, [
                        'name' => $team->name,
                        'capacity' => $team->capacity,
                        'note' => $team->note,
                        'position' => $team->position,
                    ]);
                    foreach ($team->members as $m) {
                        if (isset($available[$m->worker_id])) {
                            $copy->members()->create(['worker_id' => $m->worker_id]);
                        }
                    }
                    if ($team->leader_id && isset($available[$team->leader_id]) && $copy->members()->where('worker_id', $team->leader_id)->exists()) {
                        $copy->update(['leader_id' => $team->leader_id]);
                    }
                }
            }
        });
    }

    /** Delete a day's teams one by one so their chats are cleaned up too. */
    public function clearDay(Event $event, string $date): void
    {
        $event->teams()->whereDate('date', $date)->get()->each->delete();
    }
}
