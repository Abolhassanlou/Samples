<?php

namespace Modules\Shift\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use Modules\Core\Traits\ApiResponse;
use Modules\Shift\Http\Requests\EventTeamRequest;
use Modules\Shift\Models\Event;
use Modules\Shift\Models\EventTeam;
use Modules\Shift\Models\EventTeamMember;
use Modules\Shift\Services\EventTeams;

/**
 * Teams inside an Event (a car, a crew, a station), one set per day.
 * Everything under /events/{event}/teams needs shifts.dispatch (route
 * level). Every mutation answers with the full day-by-day picture, so the
 * admin screen just replaces its state.
 */
class EventTeamController extends Controller
{
    use ApiResponse;

    public function index(Event $event, EventTeams $teams)
    {
        return $this->success($teams->payload($event));
    }

    public function store(EventTeamRequest $request, Event $event, EventTeams $teams)
    {
        $data = $request->validated();
        $teams->create($event, $data['date'], $data);

        return $this->success($teams->payload($event), 'Team created', 201);
    }

    public function update(EventTeamRequest $request, Event $event, EventTeam $team, EventTeams $teams)
    {
        abort_unless($team->event_id === $event->id, 404);
        $data = $request->validated();

        if (array_key_exists('capacity', $data) && $data['capacity'] !== null && $team->members()->count() > $data['capacity']) {
            throw ValidationException::withMessages([
                'capacity' => ["{$team->name} already has {$team->members()->count()} people — move someone out first."],
            ]);
        }

        if (! empty($data['leader_id']) && ! $team->members()->where('worker_id', $data['leader_id'])->exists()) {
            throw ValidationException::withMessages(['leader_id' => ['The lead has to be a member of the team.']]);
        }

        $team->update(array_filter([
            'name' => isset($data['name']) && trim($data['name']) !== '' ? trim($data['name']) : null,
        ]) + array_intersect_key($data, array_flip(['capacity', 'note', 'leader_id'])));

        return $this->success($teams->payload($event), 'Team updated');
    }

    public function destroy(Event $event, EventTeam $team, EventTeams $teams)
    {
        abort_unless($team->event_id === $event->id, 404);
        $team->delete(); // the Chat module removes the team's chat with it

        return $this->success($teams->payload($event), 'Team deleted');
    }

    public function addMember(Request $request, Event $event, EventTeam $team, EventTeams $teams)
    {
        abort_unless($team->event_id === $event->id, 404);
        $data = $request->validate(['worker_id' => ['required', 'integer', 'exists:users,id']]);

        $teams->addMember($team, $data['worker_id']);

        return $this->success($teams->payload($event), 'Added to the team');
    }

    public function removeMember(Event $event, EventTeam $team, int $workerId, EventTeams $teams)
    {
        abort_unless($team->event_id === $event->id, 404);
        $teams->removeMember($team, $workerId);

        return $this->success($teams->payload($event), 'Removed from the team');
    }

    /** { date, size } — rebuild that day as teams of at most `size`. */
    public function split(Request $request, Event $event, EventTeams $teams)
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'size' => ['required', 'integer', 'min:1', 'max:99'],
        ]);

        $teams->split($event, $data['date'], $data['size']);

        return $this->success($teams->payload($event), 'Teams created');
    }

    /** { from_date, to_dates[] } — reuse one day's layout on other days. */
    public function copy(Request $request, Event $event, EventTeams $teams)
    {
        $data = $request->validate([
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_dates' => ['required', 'array', 'min:1'],
            'to_dates.*' => ['date_format:Y-m-d'],
        ]);

        $teams->copyDay($event, $data['from_date'], $data['to_dates']);

        return $this->success($teams->payload($event), 'Teams copied');
    }

    /**
     * The signed-in worker's own upcoming teams — what the "Your team"
     * card in the worker portal reads. Self-scoped, no permission needed.
     */
    public function mine(Request $request, EventTeams $teams)
    {
        $userId = $request->user()->id;

        // Make sure nobody sees a team they have since been taken off.
        $eventIds = EventTeamMember::where('worker_id', $userId)->with('team')->get()->pluck('team.event_id')->filter()->unique();
        Event::whereIn('id', $eventIds)->get()->each(fn ($event) => $teams->prune($event));

        $teamModels = EventTeam::whereHas('members', fn ($q) => $q->where('worker_id', $userId))
            ->whereDate('date', '>=', now()->toDateString())
            ->with(['event', 'leader', 'members.worker'])
            ->orderBy('date')
            ->get();

        return $this->success($teamModels->map(fn (EventTeam $team) => $teams->present($team) + [
            'event_title' => $team->event?->title,
            'location_address' => $team->event?->location_address,
            'leader_name' => $team->leader?->name,
            'is_leader' => (int) $team->leader_id === (int) $userId,
        ])->values());
    }
}
