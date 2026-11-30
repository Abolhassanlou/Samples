# Shift Module

The actual work a company posts, workers express interest in, and a dispatcher assigns. This is the module that answers "can a Company Admin/Dispatcher assign work to a worker" — yes, via `POST /api/shifts/{shift}/assignments`. **This module is now feature-complete** against the original design (see `project-business-model.md`).

## Event grouping and dynamic per-role headcounts

- **`Event`** — groups multiple Shifts under one big occasion sharing a client/location (e.g. a wedding needing separate Shifts for drivers and guards). Fully optional.
- **`ShiftRole`** — a dynamic, company-defined catalog of position types (e.g. "Driver", "Coordinator"). Deliberately **not** a fixed enum — same philosophy as Employee's `Qualification` catalog.
- **`ShiftPosition`** — "this Shift needs N of role X", with an optional per-position `hourly_rate` override.

**Backward compatibility:** a Shift with zero `ShiftPosition` rows works exactly as before — plain `quantity_needed` headcount, no role distinction. `Shift::isFull()` automatically switches to "every position full" only once a Shift actually has positions.

## Per-position qualification requirements (not just per-shift)

`ShiftQualification` can scope a requirement to one specific `ShiftPosition` (`shift_position_id` set) instead of the whole Shift — necessary because different roles on the same Shift often need completely independent qualifications. A combined "Math & English" class, for example, is one Shift with two positions: the Math-teacher position requires a Math qualification, the English-teacher position requires an unrelated English one — nobody should need both just to be assignable to either role.

This changes what `ShiftVisibility` actually checks once a Shift has positions: a worker doesn't need to satisfy every position's requirements, only **at least one**. Qualifying for just the Math-teacher role is enough to see the shift at all, even with zero English qualification. Shift-wide requirements (`shift_position_id` null) only apply to a Shift with no positions at all — once positions exist, define requirements per-position instead (see `POST /api/shifts/{shift}/qualifications`, which now accepts an optional `shift_position_id`).

## Waitlisting

`ShiftInterestController::store()` no longer rejects interest when a shift/position is already full — it records the interest as `waitlisted` instead of `pending`. A dispatcher can still see waitlisted workers (`GET /api/shifts/{shift}/interests`) and manually assign one if a spot opens (e.g. after an approved cancellation).

## Formal cancellation (24-hour rule)

`CancellationRequest` — a worker requests cancellation of their own assignment (`POST /api/assignments/{assignment}/cancellation-request`); it does **not** cancel immediately. `is_urgent` is computed automatically (true if less than 24 hours remain before the shift starts), and a `reason` becomes mandatory in that case. A dispatcher must review and approve/reject (`shifts.dispatch`). Approving flips the Assignment to `cancelled` and automatically reopens the slot — `Shift`/`ShiftPosition::isFull()` only count `confirmed` assignments, so nothing else needs to happen except correcting the Shift's own status label if it had been `filled`.

## Company roles on shifts ("Waiter × 5, 17:00–03:00")

`shift_roles` is the company's own catalog of roles (managed in the admin's **Event settings**: `GET/POST /shift-roles`, `PUT/DELETE /shift-roles/{id}`; the list includes `shifts_count`). In the event form every group is one role with its own people and hours; each day × group is one shift, and that shift points at its role through **`shifts.shift_role_id`** (nullable, `nullOnDelete` — deleting a role keeps its shifts, they just lose the link; older / free-typed groups have no role).

- Event create and `POST /events/{event}/shifts` accept `shifts.*.shift_role_id`; `PUT /shifts/{id}` accepts `shift_role_id` (null clears it).
- `ShiftResource` returns `shift_role_id` (and `role_name` when the role is eager-loaded — the shifts index does).
- The shift title stays "`<event> – <role name>`" (what the worker portal shows); renaming a role does not rewrite old titles.
- `shift_positions` (several roles sharing ONE shift's hours, chosen by the worker when applying) is a separate, older mechanism and is untouched.

## Teams (a car, a crew, a station — per event day)

`EventTeam` groups an Event's assigned workers **for one day**: "Car 1" with four passengers, a table crew, an entrance team. It is deliberately generic — the name says what it is, `capacity` how many fit (seats), `leader_id` the lead/driver, `note` the meeting point and time. Members (`EventTeamMember`) are workers; only a worker with an **active assignment on a live shift that starts that day** can be in a team, and a worker is in at most one team per day (adding them to another moves them).

When an assignment stops being active (cancelled, shift moved or deleted) the worker is dropped from the team automatically (`AssignmentTeamObserver`, plus a prune before every read). The Chat module opens a group chat per team — see its README.

```
GET    /api/events/{event}/teams                      day by day: assigned workers (with their team) + teams with members
POST   /api/events/{event}/teams                      { date, name?, capacity?, note? }
POST   /api/events/{event}/teams/split                { date, size }  rebuild that day as teams of at most `size`, as even as possible (7 / 4 -> 4 + 3)
POST   /api/events/{event}/teams/copy                 { from_date, to_dates[] }  reuse one day's layout; only people also assigned on the target day come along
PUT    /api/events/{event}/teams/{team}               { name?, capacity?, note?, leader_id? }   leader must be a member; capacity not below the current size
DELETE /api/events/{event}/teams/{team}               also deletes the team's chat
POST   /api/events/{event}/teams/{team}/members       { worker_id }   422 if not assigned that day or the team is full
DELETE /api/events/{event}/teams/{team}/members/{workerId}
GET    /api/my-teams                                  the signed-in worker's upcoming teams (members, lead, note, chat_conversation_id)
```

All `events/{event}/teams…` routes need `shifts.dispatch`; every one answers with the same day-by-day payload as the GET. `TransportGroup` (below) is the older, assignment-based vehicle list; Teams covers the same need without needing a "Driver" position, and adds the chat.

## Transport (per-vehicle, per-Event)

`TransportGroup` — one vehicle for an Event, with a designated driver (that driver's own `Assignment`, typically to a "Driver"-role `ShiftPosition`) and a list of other workers' `Assignment`s riding along (`transport_group_passengers` pivot). Scoped under `/api/events/{event}/transport-groups`, gated by `shifts.dispatch` (assigning transport is a dispatching concern).

## Install

1. Place this folder at `Modules/Shift`, `php artisan module:enable Shift`, `composer dump-autoload`.
2. Depends on **Organization** (`Branch`), **Client** (`Client`), **Authentication** (`User`), and **Employee** (`Worker`, `CompanyWorker`, `EmploymentContract`, `WorkerQualification`, `Qualification` — for shift visibility and assignment eligibility) — install those first.
3. Migrations live in `database/tenant-migrations/` — same reasoning as every other tenant-scoped module (see Authentication's README).

## Assignment eligibility (see `Services/WorkerEligibility.php`)

`AssignmentController::store()` refuses to assign a worker who isn't currently eligible. All of these must hold — see Employee module's README for the full `Worker`/`CompanyWorker`/`EmploymentContract` split this checks across:

1. `Worker.status` is `active`
2. `work_authorization_status` is `valid` or `not_required`
3. `work_authorization_expiry_date`, if set, hasn't already passed — it's valid **through the end of that day** (refused from the next day; this used to be `isPast()`, which refused on the expiry day itself and disagreed with the directory's `?eligible=1` filter) — checked independently of #2, as a safety net for stale status (an admin who forgets to flip status to `expired` the day a document lapses). Applies even when status is `not_required`: a passport/ID still expires for an EU/EEA/Swiss/Austrian citizen who needs no visa (see PersonalDetailsForm.vue in worker-portal, which now asks that citizen for their passport's own expiry date, not just a visa-holder's)
4. their `CompanyWorker.status` is `active`
5. they have at least one `EmploymentContract` that's currently active (`status=active` and not past its `end_date`)

A worker missing any of these gets a clear 422, not a silent failure. This is a hard gate at assignment time — separate from `ShiftVisibility` (which only controls whether a worker *sees* a shift at all).

## Two ways to fill a shift: `staffing_mode`, and "Find workers"

`staffing_mode` is `open` (default — exactly how every shift worked before: workers browse it, express interest, a dispatcher picks) or `assign` (the dispatcher chooses the people and each one confirms). An `assign` shift is hidden from every worker who isn't assigned to it — `ShiftVisibility::scopeFor()` only lets it through for someone with a live assignment (`pending_worker_confirmation` or `confirmed`), which is also what lets that worker open it from their own Jobs list — and `POST /shifts/{shift}/interest` answers 422 for it. A dispatcher/admin always sees everything, as before. The assignment itself is unchanged: `POST /shifts/{shift}/assignments` creates it as `pending_worker_confirmation` and the worker confirms with `POST /assignments/{id}/confirm`.

`GET /api/shifts/{shift}/candidates` ([shifts.dispatch]) is the list a dispatcher picks from — `Services/ShiftCandidates.php`. It takes every worker `WorkerEligibility` allows to be assigned at all (the same rule the Assign button enforces; `isAssignableWorker()` is the rule on an already-loaded `Worker`, `isAssignable()` just looks one up first, so the two can't drift apart) and works out, for **this** shift: whether they hold the required qualifications (and what's missing), how much of the shift's hours they've offered (`availability` = `full` / `partial` / `none`, with the free stretches), whether another live booking overlaps (`conflict`), and whether they're already on it or applied (`status`). Availability counts dated rows for that date plus weekly-template rows for that weekday — the same union the Workers directory's "available at" filter uses — and a shift over midnight is split per calendar date, like `ReservedTimes`. Sorted `best` (qualified, free the whole time, no clash) → `partial` → `unavailable` → `unqualified`, same-branch workers first within each. Response: `{ requirements: [names], candidates: [...], not_assignable_count }`. `can_assign` is spelled out per candidate: false if they're already on the shift, or if they lack a requirement on a `strict` shift.

That last part is enforced, not just displayed: on a `strict` shift `POST /shifts/{shift}/assignments` now answers 422 if the worker is missing a qualification the shift (or the chosen position) requires — `strict` already hid the shift from such workers, so assigning one by hand contradicted it. Switch the shift to `warn` or `override` to assign someone anyway (`warn` still flags the mismatch on the dispatcher's lists). A shift with no requirements is unaffected.

Needs `tenants:migrate` (adds `shifts.staffing_mode`).

## Reserved hours (`Services/ReservedTimes.php`)

Employee's availability editor won't let a worker remove availability for hours they're already booked into. Employee only knows a `ReservedTimeProvider` contract; this module implements it and binds it in `ShiftServiceProvider::register()` (see the Employee README, "Dated availability" → "Booked hours can't be removed", for why the dependency points this way).

An hour is **reserved** when the worker has an assignment with status `pending_worker_confirmation` or `confirmed` on a shift whose own status isn't `cancelled`. Pending counts, not only confirmed — once a dispatcher has placed someone the time is spoken for whether or not they've tapped Confirm. An interest (not yet an assignment) reserves nothing. Nothing is stored: it's computed from live assignment/shift status, so cancelling an assignment (or the shift) releases the hours immediately, with no flag to clear. Reserved means reserved even when the shift is still weeks away — only a cancelled booking frees the time.

A shift that crosses midnight is split per calendar date (22:00–02:00 becomes 22:00–23:59 on the first date and 00:00–02:00 on the next; ending exactly at midnight stays within the first date). Times are compared exactly as stored on the shift — the wall-clock values an admin typed — against the wall-clock hours of the availability grid.

## Re-confirmation on shift changes

A worker who already confirmed an assignment did so based on a specific time and place — if a dispatcher then edits `starts_at`, `ends_at`, or `location_address` on that shift (`PUT /api/shifts/{shift}`), every `confirmed` assignment on it resets to `pending_worker_confirmation` (`confirmed_at` cleared too), so the worker has to look at the new details and confirm again rather than silently staying "confirmed" for a shift that's moved under them. If the shift had been `filled`, it reverts to `partially_filled` accordingly.

Only timing/location trigger this — editing the description, contact names, rate, or qualification policy doesn't, since none of those affect whether a worker who already said yes can actually still make it. `pending_worker_confirmation` assignments (not yet confirmed at all) and `pending`/`waitlisted` interests aren't touched either way — they haven't committed to anything yet, so they just see the updated details whenever they act.

Date comparison uses `Carbon::parse(...)->equalTo(...)`, not a raw string comparison — the incoming request value and the stored Carbon value's string form don't match byte-for-byte even for the identical moment (different formats), so a naive string check would falsely trigger this reset on every edit, not just ones that actually change the time.

**`Assignment.change_note`**: set alongside the reset, to a plain-language summary of exactly what changed (e.g. `"Time changed from Mon, Sep 15, 8:00 PM–11:00 PM to Mon, Sep 15, 9:00 PM–12:00 AM."`) — built from the shift's OLD values (captured before `$shift->update()` overwrites them) and its new ones. Without this, a worker asked to re-confirm would have no way to tell what actually changed short of comparing the new details against memory. Cleared back to `null` once the worker re-confirms (`AssignmentController::confirm()`), so it never shows stale info. Exposed on `AssignmentResource` — the worker-portal Jobs tab surfaces it prominently on the affected card/detail view.

## `Event.requires_contract` — auto-creating a per-placement Überlassungsmitteilung

When an Event has `requires_contract: true`, successfully assigning a worker to any Shift under it automatically creates (find-or-create — never duplicated per worker per event) an Employee-module `EmploymentContract` with `contract_type: assignment_notice` (Überlassungsmitteilung — Austrian staff-leasing notification law), `event_id` set, and `status: pending_signature`. See `AssignmentController::ensureAssignmentNotice()`.

**This is layered on top of `WorkerEligibility`, not a replacement for it.** The eligibility check above (which requires an already-*active general* contract) still runs first and can still reject the assignment — a worker with zero contracts at all can't get assigned to a `requires_contract` Event any more than any other Shift. Once assigned, the *additional* `assignment_notice` row is what the worker signs to confirm that specific placement — a second, lighter document layered on top of their already-active general contract, not a way around it.

The auto-created row starts with no document file attached (`EmploymentContract.file_path` is null) — an admin/dispatcher should attach the actual notification document (`PUT /api/users/{worker}/contracts/{contract}`, multipart) shortly after, before the worker is expected to read and sign it.

## Permissions used (already seeded by Authorization)

- `shifts.create` — create/edit shifts, events, shift roles, and positions
- `shifts.dispatch` — view who's interested/waitlisted, assign workers, manage transport groups, process cancellation requests, see `client_billing_rate`
- Viewing (shifts, events, roles) and expressing/withdrawing interest require no special permission beyond being an authenticated company user.

## Endpoints

```
GET    /api/events
GET    /api/events/{event}
GET    /api/events/{event}/shifts
POST   /api/events                          { branch_id, title, shifts:[{starts_at,ends_at,quantity_needed?}], visibility?, ... }   [shifts.create]
PUT    /api/events/{event}                  { title?, description?, location_address?, visibility?, ... }   [shifts.create]
DELETE /api/events/{event}                  (draft only)                                                  [shifts.create]
POST   /api/events/{event}/shifts           { shifts:[{starts_at,ends_at,quantity_needed?}], ... }         [shifts.create]
POST   /api/events/{event}/cancel           cancels every shift still to happen, emails assigned workers   [shifts.create]

GET    /api/shift-roles
POST   /api/shift-roles                     { name, description? }                                       [shifts.create]
PUT    /api/shift-roles/{shift_role}                                                                       [shifts.create]
DELETE /api/shift-roles/{shift_role}                                                                        [shifts.create]

GET    /api/shifts                          each shift includes confirmed_workers ([{worker_id, name}]) alongside the existing confirmed_count, so an admin sees who's confirmed at a glance without a click-through per shift
GET    /api/shifts/{shift}
POST   /api/shifts                          { event_id?, branch_id, client_id?, title, ..., quantity_needed?, starts_at, ends_at }   [shifts.create]
PUT    /api/shifts/{shift}                  also accepts { status } now — "Disable" on the admin page just sets status: cancelled through this. Changing starts_at/ends_at/location_address resets any already-`confirmed` assignment back to `pending_worker_confirmation` (see "Re-confirmation on shift changes" below)   [shifts.create]
DELETE /api/shifts/{shift}                  permanent — cascades to positions, qualifications, interests, and assignments tied to it; prefer PUT { status: cancelled } unless that's genuinely wanted   [shifts.create]

GET    /api/shifts/{shift}/positions
POST   /api/shifts/{shift}/positions        { shift_role_id?, quantity_needed, hourly_rate? }             [shifts.create]
PUT    /api/shifts/{shift}/positions/{position}                                                             [shifts.create]
DELETE /api/shifts/{shift}/positions/{position}                                                             [shifts.create]

POST   /api/shifts/{shift}/interest         { shift_position_id? }  worker expresses interest (waitlisted automatically if full)
DELETE /api/shifts/{shift}/interest         worker withdraws (pending or waitlisted)
GET    /api/my-interests                    the current worker's own pending/waitlisted interests across every shift, each with the full shift nested — what the worker-portal Jobs tab shows as "you're waiting on these"
GET    /api/my-assignments                  the current worker's own pending-confirmation/confirmed assignments across every shift, same nested-shift shape — "your upcoming work"

GET    /api/shifts/{shift}/interests        pending + waitlisted, for the dispatcher            [shifts.dispatch]
GET    /api/shifts/{shift}/assignments                                                            [shifts.dispatch]
GET    /api/shifts/{shift}/candidates       who could fill it, best match first — qualifications, availability across the shift's hours, clashes  [shifts.dispatch]
POST   /api/shifts/{shift}/assignments      { worker_id, shift_position_id?, transport_amount? }  [shifts.dispatch]

POST   /api/assignments/{assignment}/confirm                worker confirms their own assignment
POST   /api/assignments/{assignment}/cancellation-request   { reason? }  worker requests cancellation (reason required if <24h before start)
DELETE /api/assignments/{assignment}                        dispatcher/admin cancels directly — no approval step, immediate. Soft (sets status: cancelled, keeps the row for history), not a real delete. Distinct from the worker-initiated cancellation-request above, which needs separate approval.   [shifts.dispatch]

GET    /api/cancellation-requests                                pending queue                    [shifts.dispatch]
POST   /api/cancellation-requests/{cancellationRequest}/approve                                    [shifts.dispatch]
POST   /api/cancellation-requests/{cancellationRequest}/reject                                     [shifts.dispatch]

GET    /api/events/{event}/transport-groups
POST   /api/events/{event}/transport-groups      { driver_assignment_id, vehicle_description?, notes?, passenger_assignment_ids? }   [shifts.dispatch]
PUT    /api/events/{event}/transport-groups/{transportGroup}                                                                          [shifts.dispatch]
DELETE /api/events/{event}/transport-groups/{transportGroup}                                                                          [shifts.dispatch]
```

## Field visibility note

`client_billing_rate` on `ShiftResource` is only returned to users with `shifts.dispatch` — Workers never see it, matching the project's rule that worker pay rate and client billing rate must never be visible to the same audience.

## Shift visibility (qualification + branch access)

A Dispatcher/Admin (`shifts.dispatch`) always sees every Shift, unfiltered — full visibility is required to manage. A plain Worker only sees a Shift if **both** hold (see `Services/ShiftVisibility.php`):

1. **Access** — either:
   - the Shift's own `branch_id` is the worker's home branch (`CompanyWorker.home_branch_id`, from Employee), **or**
   - the worker has been explicitly activated for that Shift's Event via `EventWorkerAccess`.
2. **Qualification** — the worker holds *every* qualification required for **at least one** of the Shift's positions (see "Per-position qualification requirements" above) — unless `qualification_policy` says otherwise:

| `qualification_policy` | Who sees it | What a dispatcher sees afterward |
|---|---|---|
| `strict` (default) | Only workers who qualify for at least one position | Nothing extra — everyone who could act already qualifies |
| `override` | Everyone, regardless of qualification | Nothing extra — no warning, ever |
| `warn` | Everyone, regardless of qualification | A `qualification_warning: true` flag on that worker's `ShiftInterestResource`/`AssignmentResource` if they don't actually meet the requirement |

`override` and `warn` are both opt-in escape hatches for staffing shortages (e.g. an unpopular night shift nobody qualified wants) — they only differ in whether a dispatcher gets told about the mismatch afterward. Set the policy when creating/editing a shift: `POST /api/shifts { ..., qualification_policy: warn }` (`shifts.create`, same as any other shift field). A Shift with no requirements at all is visible to anyone who passes the access check regardless of policy.

A third, independent filter applies only to `GET /api/shifts` (not `show`): a Worker only sees shifts with `status: open` or `partially_filled` in this browsable list — `cancelled`/`filled`/`in_progress`/`completed` ones are excluded, even if access+qualification both pass. (Bug fixed in this pass: the filter originally only allowed `open`, which meant a shift vanished from every worker's browsable list the moment even one assignment was confirmed — even with `quantity_needed > 1` still leaving open spots, since confirming an assignment moves a shift from `open` straight to `partially_filled`, not `filled`.) A dispatcher/admin sees every status here too. This is separate from the access/qualification rule above and applies on top of it.

Failing the check under `strict` **hides** the shift entirely (404 on direct access, absent from the list) — it is never shown disabled/greyed out, per this project's explicit design choice. This applies to `GET /api/shifts`, `GET /api/shifts/{shift}`, and `POST /api/shifts/{shift}/interest` alike.

### Cross-branch access is two steps, on purpose

By default, only a Shift's own branch can see it. To let workers from **another** branch in on an Event:

1. Someone with `shifts.dispatch` grants that whole branch visibility: `POST /api/events/{event}/branch-access { branch_id }`. This alone does **not** show anything to any worker yet.
2. That branch's own admin/dispatcher then activates specific workers, one at a time: `POST /api/events/{event}/worker-access { worker_id }`. This is rejected with a 422 if the worker's home branch hasn't been granted access in step 1 first.

### Endpoints (visibility-related)

```
GET    /api/shifts/{shift}/qualifications
POST   /api/shifts/{shift}/qualifications           { qualification_id, shift_position_id? }   [shifts.create]
DELETE /api/shifts/{shift}/qualifications/{qualification}                                [shifts.create]

GET    /api/events/{event}/branch-access
POST   /api/events/{event}/branch-access            { branch_id }                        [shifts.dispatch]
DELETE /api/events/{event}/branch-access/{branchAccess}                                   [shifts.dispatch]

GET    /api/events/{event}/worker-access
POST   /api/events/{event}/worker-access            { worker_id }                        [shifts.dispatch]
DELETE /api/events/{event}/worker-access/{workerAccess}                                   [shifts.dispatch]
```

## Still open

- Waitlisted workers aren't auto-promoted to `pending` when a slot reopens; a dispatcher currently has to notice and assign manually.
- `EventWorkerAccessController` checks that the worker's *branch* was granted access, but doesn't separately verify the acting dispatcher actually belongs to that branch (Organization's `UserBranch`) — anyone with `shifts.dispatch` company-wide can activate any worker today. Tightening this to branch-scoped dispatchers is a possible future refinement.

### Shift status follows the live assignments

`Shift::syncStatus()` derives the staffing status from the active assignments:

| Status | Meaning |
|---|---|
| `open` | nobody assigned (removed/cancelled ones don't count) |
| `awaiting_confirmation` | someone is assigned, nobody has confirmed yet |
| `partially_filled` | at least one confirmed, headcount not reached |
| `filled` | headcount reached with confirmed workers |

It runs after a dispatcher assigns or removes someone, a worker confirms, a cancellation request is approved, and any shift edit (time/location changes reset confirmations). `in_progress`, `completed` and `cancelled` are left alone. Workers still see `awaiting_confirmation` shifts in the browse list (spots remain). The Find workers list works in every one of these states. `ShiftResource` also returns `awaiting_count`. Removed assignments stay as `cancelled` rows for history and the admin list hides them. Migration `2024_05_07_000001` fixes existing shifts stuck on a stale `partially_filled`.

Assigning a worker who was removed earlier revives their `cancelled` row for that shift (the `assignments` table is unique on shift + worker) instead of inserting a duplicate.

## Emails to workers

Everything a worker should know about a shift reaches them by email, through `ShiftNotifier` (plain-text `ShiftNotificationMail`, one template, wording per kind):

| Trigger | Email |
|---|---|
| Dispatcher assigns them | "New shift for you" — asks them to confirm |
| They confirm | confirmation receipt |
| Dispatcher removes them | "You were removed from a shift" |
| Shift time or location edited | "Shift changed" with what changed (and "please confirm again" if they hadn't confirmed) |
| Shift disabled (cancelled) | "Shift cancelled" |
| Shift deleted | "Shift removed" (skipped if it was already cancelled or over) |
| Their cancellation request decided | approved / not approved |
| 24 h and 1 h before the start | reminder (pending workers are nudged to confirm) |

Only active assignments (awaiting confirmation or confirmed) are mailed. A failed send is logged and never blocks or undoes the action. Reminders are sent by `php artisan shifts:send-reminders`, scheduled every five minutes by the module itself, so the server needs the normal `* * * * * php artisan schedule:run` cron entry. Each reminder goes out once per assignment (`shift_reminders`); it is skipped if the worker was assigned after it was due (the assignment mail already carried the time), the day reminder is skipped when the shift is under an hour away, and a time change re-arms both. Times are shown as stored, i.e. in `APP_TIMEZONE`.

Config / env: `SHIFT_EMAILS=false` silences everything (testing), `WORKER_PORTAL_BASE_URL` (default `http://localhost:5174`) is where the links point (`/jobs`), the reminder offsets are `shift.reminder_day_minutes` / `shift.reminder_hour_minutes`. Mail delivery itself is Laravel's usual `MAIL_*` settings; `MAIL_MAILER=log` writes the emails to `storage/logs/laravel.log`.

The sender's display name is the company's name (`tenant('name')`, e.g. "Guardian Security Five"); the address is always `MAIL_FROM_ADDRESS`, since mail servers only accept verified senders. The worker invitation mail does the same.

A qualification a worker holds only counts while it is valid — judged on the day the shift starts (see the Employee module's README, "Qualifications: expiry…"). So a first-aid certificate that lapses before a shift keeps that worker out of its "qualified" group and, on a strict shift, blocks the assignment.

A worker's own claim (a qualification the worker fills in) counts only once verified, unless that qualification is set to trust it. An internal-only qualification is never named to a worker, including in a shift's required qualifications.


## Events: days, and who sees them (draft / public / private)

An event is a container of shifts — **one shift per day**. A one-day event has one shift, a multi-day or repeating one has several. `POST /api/events` takes the event and its days in one request (`shifts: [{ starts_at, ends_at, quantity_needed?, title?, hourly_rate?, fixed_amount?, qualification_ids? }]`, up to 366) plus defaults shared by every day (`quantity_needed`, `rate_type`, `hourly_rate`/`fixed_amount`, `qualification_policy`, `staffing_mode`); the event's own start/end are worked out from the days. The admin panel builds that list from "one day / several days in a row / repeats weekly" and lets the admin check and edit each day first — the API only ever sees concrete days. `POST /api/events/{event}/shifts` adds more days later.

`events.visibility` (default `draft` when created through the API; rows that existed before the migration became `public`):

| value | who sees its shifts | assigning |
|---|---|---|
| `draft` | nobody but admins/dispatchers | refused (422) — publish first |
| `public` | every worker the normal `ShiftVisibility` rules let through (home branch, qualifications, `staffing_mode`) — they can apply | yes |
| `private` | only a worker with a live assignment (waiting to confirm, or confirmed) on **any** shift of the event, and then **all** of its shifts; branch/qualification/staffing rules don't apply | yes |

The rule lives in `ShiftVisibility::scopeFor()`; `GET /events`, `/events/{id}` and `/events/{id}/shifts` use it too, so a worker never gets a draft or someone else's private event (404 / filtered out). Going back to `draft` is refused while anyone is assigned. Public ↔ private is free either way; making a public event private hides it from everyone not assigned (applications stay on record).

**Groups with different hours.** An event that needs several kinds of workers at different times (3 guards 08–16, 2 drivers 14–22) is simply more than one shift per day: the admin panel crosses the days with the groups and sends one entry per day × group, each with its own `title` ("Event – Guards"), times, headcount, pay and `qualification_ids` (saved as the shift's requirements).

Editing an event: `title` (also as the prefix of a group's title) and `description` follow into the shifts that still carry the old text (a shift edited by hand keeps its own). A new `location_address` goes into the shifts that still have the old address through the same path as editing a shift (`ShiftController::applyChanges()`): assigned workers are asked to confirm again and emailed. `POST events/{event}/cancel` cancels each remaining shift that way, so every assigned worker gets the cancellation email. `DELETE` removes the event for good, whatever its state, together with its shifts (`shifts.event_id` is `nullOnDelete`, so they are deleted explicitly rather than left behind as standalone shifts). Workers still assigned to a shift that has not happened get the "shift removed" email, as when one shift is deleted. Cancelling keeps the history; deleting is for an event made by mistake.

Migration: `2024_05_13_000001_add_visibility_to_events_table` (`php artisan tenants:migrate`).

**Old standalone shifts.** `2024_05_14_000001_wrap_standalone_shifts_in_events` gives every shift that has no event an event of its own (one day, one shift), so they appear in the admin's event list. `staffing_mode = assign` becomes a `private` event (only the assigned people ever saw it), anything else `public`. It is not reversible. There is no UI for creating a shift without an event any more.
