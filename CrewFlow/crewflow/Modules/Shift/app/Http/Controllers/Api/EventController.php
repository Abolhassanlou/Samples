<?php

namespace Modules\Shift\Http\Controllers\Api;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\Core\Traits\ApiResponse;
use Modules\Organization\Services\BranchAccessService;
use Modules\Shift\Http\Requests\EventRequest;
use Modules\Shift\Http\Requests\EventShiftsRequest;
use Modules\Shift\Http\Resources\EventResource;
use Modules\Shift\Http\Resources\ShiftResource;
use Modules\Shift\Models\Assignment;
use Modules\Shift\Models\Event;
use Modules\Shift\Models\Shift;
use Modules\Shift\Models\ShiftInterest;
use Modules\Shift\Models\ShiftQualification;
use Modules\Shift\Services\ShiftNotifier;
use Modules\Shift\Services\ShiftVisibility;

/**
 * Authorization for every mutating action here is handled entirely at
 * the route level (permission:shifts.create in routes/api.php).
 *
 * An event is a container of shifts — one per day (a one-day event has one, a
 * multi-day or recurring one has several). Its `visibility` (draft / public /
 * private, see Event) decides who sees them. Reading is open to any company
 * user, but a worker only gets the events the visibility rule lets through —
 * a draft or somebody else's private event is not there for them (404).
 */
class EventController extends Controller
{
    use ApiResponse;

    private const LIVE = ['pending_worker_confirmation', 'confirmed'];

    public function index(Request $request)
    {
        $query = Event::withCount(['shifts', 'activeShifts'])
            ->withSum('activeShifts as needed_total', 'quantity_needed')
            ->orderByDesc('starts_at');

        if (! $request->user()->can('shifts.dispatch')) {
            $query->whereHas('shifts', fn ($q) => ShiftVisibility::scopeFor($q, $request->user()));
        }

        // Restricted to some branches: only the events of those branches.
        $allowedBranches = BranchAccessService::make()->allowedFor($request->user());
        if ($allowedBranches !== null) {
            $query->whereIn('branch_id', $allowedBranches);
        }

        $events = $query->get();

        // Distinct people with a live assignment, per event — one query for the whole list.
        $workers = Assignment::query()
            ->join('shifts', 'shifts.id', '=', 'assignments.shift_id')
            ->whereIn('shifts.event_id', $events->pluck('id'))
            ->whereIn('assignments.status', self::LIVE)
            ->groupBy('shifts.event_id')
            ->select('shifts.event_id', DB::raw('COUNT(DISTINCT assignments.worker_id) as total'))
            ->pluck('total', 'event_id');

        // Places already filled (a live assignment is one place), per event.
        $filled = Assignment::query()
            ->join('shifts', 'shifts.id', '=', 'assignments.shift_id')
            ->whereIn('shifts.event_id', $events->pluck('id'))
            ->where('shifts.status', '!=', 'cancelled')
            ->whereIn('assignments.status', self::LIVE)
            ->groupBy('shifts.event_id')
            ->select('shifts.event_id', DB::raw('COUNT(*) as total'))
            ->pluck('total', 'event_id');

        // Distinct people waiting for an answer on any shift that still happens.
        $applicants = ShiftInterest::query()
            ->join('shifts', 'shifts.id', '=', 'shift_interests.shift_id')
            ->whereIn('shifts.event_id', $events->pluck('id'))
            ->where('shifts.status', '!=', 'cancelled')
            ->whereIn('shift_interests.status', ['pending', 'waitlisted'])
            ->groupBy('shifts.event_id')
            ->select('shifts.event_id', DB::raw('COUNT(DISTINCT shift_interests.worker_id) as total'))
            ->pluck('total', 'event_id');

        $events->each(function (Event $e) use ($workers, $applicants, $filled) {
            $e->workers_count = (int) ($workers[$e->id] ?? 0);
            $e->filled_total = (int) ($filled[$e->id] ?? 0);
            $e->applicants_count = (int) ($applicants[$e->id] ?? 0);
        });

        return $this->success(EventResource::collection($events));
    }

    /**
     * Creates the event and one shift per day in a single step. Draft unless
     * the request says otherwise: nothing is visible or assignable until the
     * admin publishes it (publicly, or privately to the people they assign).
     */
    public function store(EventRequest $request)
    {
        $data = $request->validated();
        abort_unless(BranchAccessService::make()->canAccess($request->user(), $data['branch_id'] ?? null), 403, 'This branch is not one of yours.');
        $days = collect($data['shifts']);

        $event = DB::transaction(function () use ($request, $data, $days) {
            $event = Event::create([
                ...collect($data)->only([
                    'branch_id', 'client_id', 'title', 'description',
                    'location_address', 'location_lat', 'location_lng',
                ])->all(),
                ...$this->locationFields($data),
                'starts_at' => $days->min('starts_at'),
                'ends_at' => $days->max('ends_at'),
                'requires_contract' => $data['requires_contract'] ?? false,
                'visibility' => $data['visibility'] ?? Event::DRAFT,
                'created_by' => $request->user()->id,
            ]);

            $this->createShifts($event, $data, $request->user()->id);

            return $event;
        });

        return $this->success($this->present($event), 'Event created', 201);
    }

    public function show(Request $request, Event $event)
    {
        $this->authorizeView($request, $event);

        return $this->success($this->present($event));
    }

    /**
     * Details and visibility. Title and description follow into the shifts that
     * still carry the old text (one that was edited by hand is left alone); a
     * new address goes the same way and, like any location change, asks the
     * assigned workers to confirm again and emails them.
     */
    public function update(EventRequest $request, Event $event)
    {
        $data = $request->validated();
        $this->guardBranch($event);
        abort_unless(BranchAccessService::make()->canAccess($request->user(), $data['branch_id'] ?? $event->branch_id), 403, 'This branch is not one of yours.');

        if (($data['visibility'] ?? $event->visibility) === Event::DRAFT && $event->visibility !== Event::DRAFT) {
            if ($this->hasLiveAssignments($event)) {
                return $this->error('This event already has workers assigned — remove them first, or keep it private or public.', 422);
            }
        }

        $old = $event->only(['title', 'description', 'location_address']);
        $oldPlace = $event->only(self::PLACE_FIELDS);

        DB::transaction(function () use ($event, $data, $old) {
            $event->update(collect($data)->only([
                'branch_id', 'client_id', 'title', 'description', 'location_address',
                'location_lat', 'location_lng', 'starts_at', 'ends_at', 'requires_contract', 'visibility',
            ])->all());

            // The kind of place and its details (meeting point, online link) go together.
            if (collect(self::PLACE_FIELDS)->contains(fn ($key) => array_key_exists($key, $data))) {
                $event->update($this->locationFields(array_merge($event->only(self::PLACE_FIELDS), $data)));
            }

            if (array_key_exists('title', $data) && $data['title'] !== $old['title']) {
                // "Old title" and "Old title – Guards" both follow; a shift renamed to
                // something else by hand does not.
                $event->shifts()->get()
                    ->filter(fn (Shift $s) => str_starts_with($s->title, $old['title']))
                    ->each(fn (Shift $s) => $s->update(['title' => $data['title'].substr($s->title, strlen($old['title']))]));
            }

            if (array_key_exists('description', $data) && $data['description'] !== $old['description']) {
                $event->shifts()->where('description', $old['description'])->update(['description' => $data['description']]);
            }
        });

        $addressChanged = array_key_exists('location_address', $data) && $data['location_address'] !== $old['location_address'];
        $placeChanged = $event->refresh()->only(self::PLACE_FIELDS) != $oldPlace;

        if ($addressChanged || $placeChanged) {
            $controller = app(ShiftController::class);

            // One change per shift, so the workers get one email and one "confirm again".
            foreach ($event->shifts()->get() as $shift) {
                $change = [];

                if ($addressChanged && $shift->location_address === $old['location_address']) {
                    $change['location_address'] = $data['location_address'];
                }

                // Days that are over keep what they were.
                if ($placeChanged && $shift->status !== 'cancelled' && $shift->ends_at->isFuture()) {
                    $change += [
                        'location_type' => $event->location_type,
                        'meeting_address' => $event->meeting_address,
                        'meeting_at' => $event->meetingAt($shift->starts_at),
                        'online_link' => $event->online_link,
                        'online_instructions' => $event->online_instructions,
                    ];
                }

                if ($change) {
                    $controller->applyChanges($shift, $change);
                }
            }
        }

        return $this->success($this->present($event), 'Event updated');
    }

    /** More days for an event that exists already. */
    public function addShifts(EventShiftsRequest $request, Event $event)
    {
        $this->guardBranch($event);

        $data = $request->validated();

        DB::transaction(function () use ($event, $data, $request) {
            $this->createShifts($event, $data, $request->user()->id);

            $days = collect($data['shifts']);
            $event->update([
                'starts_at' => Carbon::parse($days->min('starts_at'))->min($event->starts_at),
                'ends_at' => Carbon::parse($days->max('ends_at'))->max($event->ends_at),
            ]);
        });

        return $this->success(
            ShiftResource::collection($event->shifts()->with('event')->orderBy('starts_at')->get()),
            'Shifts added',
            201
        );
    }

    /**
     * Cancels every shift of the event that is still going to happen. Each one goes
     * through the normal shift-cancelled path, so assigned workers get their email.
     */
    public function cancel(Event $event)
    {
        $this->guardBranch($event);

        $controller = app(ShiftController::class);

        $event->shifts()
            ->whereNotIn('status', ['cancelled', 'completed'])
            ->get()
            ->each(fn (Shift $shift) => $controller->applyChanges($shift, ['status' => 'cancelled']));

        return $this->success($this->present($event), 'Event cancelled');
    }

    /**
     * Removes the event and all its shifts — for an event made by mistake. Anyone
     * still assigned (and not yet told it is off) gets the "shift removed" email, as
     * when a single shift is deleted. Cancelling keeps the history; this does not.
     */
    public function destroy(Event $event)
    {
        $this->guardBranch($event);

        $notifier = app(ShiftNotifier::class);

        // Who to tell has to be read before the cascade removes the rows. A shift that
        // was already cancelled or is over needs no more mail.
        $assignments = $event->shifts()->get()->flatMap(function (Shift $shift) use ($notifier) {
            if (in_array($shift->status, ['cancelled', 'completed'], true) || $shift->ends_at->isPast()) {
                return collect();
            }

            return $notifier->activeAssignments($shift)->each->setRelation('shift', $shift);
        });

        DB::transaction(function () use ($event) {
            // One by one so each team's chat is removed with it (a database cascade would not).
            $event->teams()->get()->each->delete();
            // shifts.event_id is nullOnDelete: without this they would turn into standalone shifts.
            $event->shifts()->delete();
            $event->delete();
        });

        $assignments->each(fn ($assignment) => $notifier->deleted($assignment));

        return $this->success(null, 'Event deleted');
    }

    /**
     * Every Shift that belongs to this Event, for a quick overview
     * (e.g. "all the driver and guard shifts for this wedding"). A worker gets
     * only the ones the visibility rule lets them see.
     */
    public function shifts(Request $request, Event $event)
    {
        $this->authorizeView($request, $event);

        $query = Shift::where('event_id', $event->id)->with(['event', 'positions', 'confirmedAssignments.worker'])->withCount('pendingInterests as applicants_count')->orderBy('starts_at');

        if (! $request->user()->can('shifts.dispatch')) {
            $query = ShiftVisibility::scopeFor($query, $request->user());
        }

        return $this->success(ShiftResource::collection($query->get()));
    }

    /** Writing to an event of a branch that is not one of the user's: not there for them. */
    private function guardBranch(Event $event): void
    {
        abort_unless(BranchAccessService::make()->canAccess(request()->user(), $event->branch_id), 404);
    }

    private function authorizeView(Request $request, Event $event): void
    {
        if ($request->user()->can('shifts.dispatch')) {
            // Restricted to some branches: another branch's event is simply not there.
            abort_unless(BranchAccessService::make()->canAccess($request->user(), $event->branch_id), 404);

            return;
        }

        $visible = ShiftVisibility::scopeFor(Shift::where('event_id', $event->id), $request->user())->exists();

        abort_unless($visible, 404);
    }

    /** The event with the counts the admin pages show, whichever action returns it. */
    private function present(Event $event): EventResource
    {
        $event->loadCount(['shifts', 'activeShifts'])->loadSum('activeShifts as needed_total', 'quantity_needed');

        $event->workers_count = (int) Assignment::query()
            ->join('shifts', 'shifts.id', '=', 'assignments.shift_id')
            ->where('shifts.event_id', $event->id)
            ->whereIn('assignments.status', self::LIVE)
            ->distinct()
            ->count('assignments.worker_id');

        $event->filled_total = (int) Assignment::query()
            ->join('shifts', 'shifts.id', '=', 'assignments.shift_id')
            ->where('shifts.event_id', $event->id)
            ->where('shifts.status', '!=', 'cancelled')
            ->whereIn('assignments.status', self::LIVE)
            ->count();

        $event->applicants_count = (int) ShiftInterest::query()
            ->join('shifts', 'shifts.id', '=', 'shift_interests.shift_id')
            ->where('shifts.event_id', $event->id)
            ->where('shifts.status', '!=', 'cancelled')
            ->whereIn('shift_interests.status', ['pending', 'waitlisted'])
            ->distinct()
            ->count('shift_interests.worker_id');

        return new EventResource($event);
    }

    /** What describes where an event happens, besides its address. */
    private const PLACE_FIELDS = ['location_type', 'meeting_address', 'meeting_minutes_before', 'meeting_time', 'online_link', 'online_instructions'];

    /**
     * The place fields of an event as they are stored: only what the chosen kind of place uses
     * is kept (a meeting point has an address and a time; an online event a link), and of the
     * two ways to say when everybody meets an exact time wins over "N minutes before".
     */
    private function locationFields(array $data): array
    {
        $type = $data['location_type'] ?? 'on_site';
        $meeting = $type === 'meeting_point';
        $time = $meeting && ! empty($data['meeting_time']) ? $data['meeting_time'] : null;

        return [
            'location_type' => $type,
            'meeting_address' => $meeting ? ($data['meeting_address'] ?? null) : null,
            'meeting_time' => $time,
            'meeting_minutes_before' => $meeting && $time === null ? ($data['meeting_minutes_before'] ?? null) : null,
            'online_link' => $type === 'online' ? ($data['online_link'] ?? null) : null,
            'online_instructions' => $type === 'online' ? ($data['online_instructions'] ?? null) : null,
        ];
    }

    private function hasLiveAssignments(Event $event): bool
    {
        return Assignment::whereIn('shift_id', $event->shifts()->select('id'))
            ->whereIn('status', self::LIVE)
            ->exists();
    }

    /** One shift per day, each taking what the event already says plus the shared defaults. */
    private function createShifts(Event $event, array $data, int $userId): void
    {
        foreach ($data['shifts'] as $day) {
            $shift = Shift::create([
                'event_id' => $event->id,
                'shift_role_id' => $day['shift_role_id'] ?? null,
                'branch_id' => $event->branch_id,
                'client_id' => $event->client_id,
                'title' => ($day['title'] ?? null) ?: $event->title,
                'description' => ($day['description'] ?? null) ?: $event->description,
                'location_type' => $event->location_type ?: 'on_site',
                'meeting_address' => $event->meeting_address,
                'meeting_at' => $event->meetingAt($day['starts_at']),
                'online_link' => $event->online_link,
                'online_instructions' => $event->online_instructions,
                'location_address' => $event->location_address,
                'location_lat' => $event->location_lat,
                'location_lng' => $event->location_lng,
                'quantity_needed' => $day['quantity_needed'] ?? $data['quantity_needed'] ?? 1,
                'rate_type' => $data['rate_type'] ?? 'hourly',
                'hourly_rate' => $day['hourly_rate'] ?? $data['hourly_rate'] ?? null,
                'fixed_amount' => $day['fixed_amount'] ?? $data['fixed_amount'] ?? null,
                'client_billing_rate' => $data['client_billing_rate'] ?? null,
                'starts_at' => $day['starts_at'],
                'ends_at' => $day['ends_at'],
                'status' => 'open',
                'qualification_policy' => $data['qualification_policy'] ?? 'strict',
                'staffing_mode' => $data['staffing_mode'] ?? 'open',
                'created_by' => $userId,
            ]);

            foreach (array_unique($day['qualification_ids'] ?? []) as $qualificationId) {
                ShiftQualification::firstOrCreate([
                    'shift_id' => $shift->id,
                    'shift_position_id' => null,
                    'qualification_id' => $qualificationId,
                ]);
            }
        }
    }
}
