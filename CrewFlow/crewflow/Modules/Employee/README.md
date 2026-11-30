# Employee Module

## The core architectural decision: person ≠ contract

**A worker's contract terms are not a permanent attribute of the person.** Someone might be `Geringfügig` today and sign an entirely different contract a few months later. So contract data is never stored on the same row as personal facts — three separate tables, each with its own reason to exist:

```
users (Authentication)
  └── workers                    personal/legal facts, work authorization
        └── company_workers      the employment RELATIONSHIP (status, branch, employee number)
              └── employment_contracts   full contract HISTORY (many rows per worker over time)
```

## `workers` — personal facts only

`first_name`, `last_name` (a legal-name split, separate from `User.name` which is just a display/login name), `date_of_birth`, `status` (`pending`/`active`/`inactive`/`blocked` — the person's overall standing), and work authorization (`work_authorization_status`: `pending`/`valid`/`expired`/`not_required`/`rejected`, plus `work_authorization_type` e.g. `"Rot-Weiß-Rot Karte Plus"`, and `work_authorization_expiry_date`).

Plus a fixed baseline of personal-detail fields every company gets for free (not company-configurable — see the "Custom fields" section below for the ones that *are*):

- **Personal**: `gender` (`female`/`male`/`diverse`), `marital_status` (`single`/`married`/`separated`/`widowed`/`registered_partnership`), `nationality`, `native_language`, `social_security_number` (exactly 10 digits when provided — a value format constraint, not a presence requirement, since this endpoint also accepts partial payloads from the Address/Bank forms that never send it at all), `german_language_level` (`none`/`basic`/`conversational`/`fluent`/`native` — kept separate from the list below since it typically matters most for compliance), `languages_spoken` (a JSON array — a simple multi-select of *other* languages, no per-language proficiency, e.g. `["english", "italian"]`).
- **Address**: `street` + `house_number` (deliberately split, not one combined string — matches how these are used separately on official Austrian/German paperwork), `postal_code`, `city`, `country`, `residence_type` (`main`/`secondary` — Hauptwohnsitz/Nebenwohnsitz).
- **Bank details**: `bank_name`, `bank_account_holder_name`, `iban`, `bic`. `bank_account_holder_name` should match the worker's own name in practice, but that's only a note shown on the frontend — not a backend-enforced check, after real names proved to have too much legitimate variation (diacritics, middle names, order, joint accounts) for automated matching to work reliably.

**No contract fields here at all** — not even `home_branch_id` (that's on `company_workers` — see below).

## Which fields are actually required, and where that's enforced

`first_name`, `last_name`, `phone` (on `User`/Authentication, not here — see `PUT /api/auth/me`), `gender`, `date_of_birth`, `nationality`, and `social_security_number` are meant to be mandatory — but nothing in `WorkerRequest`'s validation rules marks them `required`. That's deliberate: `PUT /api/users/{user}/worker` is one shared endpoint that three different frontend forms (Personal details / Address / Bank details) all send *partial* payloads to — the Address form, for instance, never includes `first_name` at all, so a hard `required` rule here would reject it outright. Requiredness is enforced purely on the frontend (the Personal details form specifically, via HTML5 `required`), not the backend. `social_security_number`'s 10-digit format, by contrast, *is* backend-enforced (`regex:/^[0-9]{10}$/`) — that's a value constraint that only applies when the field is actually present, not a presence requirement, so it doesn't conflict with the other two forms' partial payloads.

## `worker_documents` — the fixed personal-document baseline

Every company gets these `document_type` values for free under `category: personal` (see "Two kinds of documents" below): `photo`, `passport`, `identity_document` (an alternative to passport, not both required), `insurance_card_front`, `insurance_card_back`, `bank_card`, `resume`, `work_permit_front`, `work_permit_back`, `driving_license` (optional — only if the worker actually has one), `meldezettel` (Austrian residence registration certificate), `residence_permit`, `criminal_record`. Under `category: work`: `certificate`, `other`. `CustomDocumentType` only ever adds to this list.

## `company_workers` — the employment relationship, no `company_id`

Deliberately **no `company_id` column**, even though the concept is "this worker's relationship with the company" — because this database already belongs to exactly one company (`stancl/tenancy`, one physical database per tenant). Adding `company_id` would be meaningless here: it could only ever hold one value in any given tenant's database. (If a worker ever needs to work for a *different* company, that's a separate `User` account in that company's own separate database — same as any other user.)

Holds: `employee_number` (nullable, **manually** entered — deliberately separate from Authentication's auto-assigned `User.personnel_number`, see below), `home_branch_id`, `works_night_shifts` (a declared preference, not inferred from availability — see the migration's docblock), `status` (`invited`/`pending`/`active`/`inactive`/`blocked`), `joined_at`, `left_at`.

### Two different "personnel numbers" — on purpose

| | `User.personnel_number` (Authentication) | `CompanyWorker.employee_number` (here) |
|---|---|---|
| Who assigns it | The system, automatically (`"0001"`, `"0002"`, ...) | The admin, by hand — any format |
| What it's for | Telling two same-named **users** apart (any user, including admins/dispatchers) in a list | The company's own real employee ID/badge number, following whatever convention that company already uses (e.g. `"MA-0048"`) |
| Required? | Always set | Optional, can be blank |

We didn't try to build one configurable-format auto-numbering algorithm to satisfy both — every company might number employees completely differently, so the honest answer is: the admin just types it in.

## `employment_contracts` — full history, one row per contract

`contract_number` (nullable, manual), `contract_type`, `work_time_model`, `is_marginal`, `weekly_hours`, `start_date`, `end_date`, `status`, `termination_date`, `termination_reason`, `notes`.

**`contract_type`** — four values (not five/six; `Lehrvertrag`/`Praktikum` deliberately excluded, add later if actually needed):

| Value | German |
|---|---|
| `employment_contract` | Echter Dienstvertrag |
| `free_service_contract` | Freier Dienstvertrag |
| `work_contract` | Werkvertrag |
| `assignment_notice` | Überlassungsmitteilung |

`assignment_notice` is different in kind from the other three, not just another option in the same list: the other three are the actual employment relationship (signed once, `event_id` typically null, and what `WorkerEligibility` checks for). `assignment_notice` is a lighter, per-placement notification — Austrian staff-leasing law's Überlassungsmitteilung — auto-created (with `event_id` set) whenever a worker is assigned to a shift under an Event with `requires_contract = true` (see Shift's `AssignmentController`). It does **not** replace or bypass the general contract requirement; a worker already needs an active general contract to be assignable at all (unchanged `WorkerEligibility` rule) — this is an *additional* per-event document layered on top. `event_id` doubles as a convenient way to look up/sort every worker who worked a given event, regardless of which contract_type their rows are.

**`work_time_model`**:

| Value | German |
|---|---|
| `full_time` | Vollzeit |
| `part_time` | Teilzeit |
| `casual` | Fallweise Beschäftigung |

`casual` matters specifically for event staffing — many workers are only booked on individual specific days, not on an ongoing part-time schedule.

**`is_marginal`** — deliberately its **own boolean**, not a fourth `work_time_model` value. A worker can be *both* `part_time` **and** marginal (`Geringfügig`) at the same time; they're independent axes, not mutually exclusive options in one list.

**No stored `duration_type`.** Whether a contract is `Unbefristet` (permanent) or `Befristet` (fixed-term) is derived from whether `end_date` is null — see `EmploymentContract::isPermanent()`. Storing it as a separate field would risk it disagreeing with the actual dates.

**`status`**: `draft` → `pending_signature` → `active` → (`expired` / `terminated` / `cancelled`). `expired` is meant to be system-determined from `end_date`, not something an admin sets by hand (not yet automated — a manual status change for now).

## Per-event vs. ongoing contracts, and the worker's own online signature

`EmploymentContract.event_id` (nullable) supports two different needs with one column instead of building separate systems for each: some companies need a fresh `work_contract` per event/project (`event_id` set); others sign one ongoing contract that covers everything (e.g. an ongoing role like teaching — typically `employment_contract`, `event_id` left null). Deliberately **not** a `belongsTo` Eloquent relationship to Shift's `Event` model — Shift already depends on Employee, so a relationship the other way would be circular; it's a plain FK column, and the frontend fetches event details separately by id when needed.

**Auto-created `assignment_notice` contracts**: when a Shift belongs to an Event with `requires_contract = true`, assigning a worker to it (see Shift's `AssignmentController::store()`) automatically creates (find-or-create, one per worker per event) an `EmploymentContract` with `contract_type: assignment_notice`, `event_id` set, and `status: pending_signature` — the worker then sees it on their profile and signs it separately from their general contract. This does **not** bypass or interact with `WorkerEligibility` — a worker still needs an already-active *general* contract (`employment_contract`/`free_service_contract`/`work_contract` with no `event_id`, or one whose own `event_id` doesn't matter to the eligibility check) before they can be assigned to anything at all. The `assignment_notice` is purely an additional per-placement document layered on top, generated *after* assignment, never a precondition for it.

**Signing**: `POST /api/users/{user}/contracts/{contract}/sign` — self-ONLY (never admin, checked inline, not by route permission), only valid when `status = pending_signature`. Sets `status: active` and stamps `signed_at`. For a general contract, this is what makes it start counting toward `WorkerEligibility` (which just looks at `status = active`, unaware of *how* it got there — signing is one path, an admin directly setting `active` is another). For an `assignment_notice`, signing simply records the worker's confirmation for that specific placement — `WorkerEligibility` never looks at these rows at all.

**The actual document**: signing means nothing if there's nothing to read first. `EmploymentContract.file_path` (nullable) holds the real contract document — an admin attaches it via `POST`/`PUT .../contracts` as `multipart/form-data` with a `file` field (same pattern as `WorkerDocumentController::store()`), alongside the other fields. `GET .../contracts/{contract}/download` (self or `users.manage`) retrieves it — a worker needs to actually read the document before they sign, not just click a button with nothing behind it. Not every contract strictly needs a file (a rough `draft`, or a very informal `casual` arrangement, might never get one) — nothing at the database level forces it, but a `pending_signature` contract with no file attached should be treated as a UI mistake, not a valid state to leave a worker in. Auto-created `assignment_notice` rows in particular start with no file at all — an admin/dispatcher should attach the actual notification document shortly after Shift auto-creates the row, before the worker is expected to sign it. Since `PUT` doesn't natively support `multipart/form-data` in most HTTP clients/browsers, updating a contract's file uses Laravel's standard method-spoofing (`POST` with `_method=PUT` in the form data). `file_path` itself is exposed on `EmploymentContractResource` (not just the `has_file` boolean) so a frontend can extract the real file extension when naming a downloaded copy — a hardcoded extension (or none at all) breaks for anything not stored as that assumed type, since `file` accepts `pdf`/`jpg`/`jpeg`/`png` alike.

## `$request->string()` vs `$request->query()` — a bug that spread across five filters

`$request->string('x')` returns a `Stringable` **object**, not a plain PHP string. Using it directly as an Eloquent `where()` value can fail to bind/match correctly — this silently broke five separate filters before this pass: `WorkerDocumentController::types()`'s category filter (found first, via a strict `===` comparison — different symptom, same root cause), then `CustomFieldDefinitionController`/`CustomDocumentTypeController`'s category filters (any newly-created question or custom document type never showed up when filtered), and `WorkerDirectoryController`'s `contract_type`/`work_time_model`/`time` filters (dispatcher search silently returning nothing for those filters). All five now use `$request->query('x')`, which returns the raw string. A full search across every other module found no further occurrences — this was isolated to Employee. `WorkerDirectoryController`'s `search` filter was never affected despite also calling `$request->string()`, since it's used inside string interpolation (`"%{$search}%"`), which calls `Stringable::__toString()` automatically — the bug is specifically about passing the object as a raw binding value, not about calling `->string()` at all.

## Self-access corrections worth knowing about

Two real gaps existed before this pass and are now fixed:

- `WorkerController::show()` had **no permission check at all** despite its own docblock claiming self-or-`users.manage` — any authenticated user could view any other worker's personal record. Now enforced inline.
- `WorkerController::update()` now allows a worker to edit their own personal facts (name, DOB, address, etc. — matching the worker portal's "My info → Personal details" section, meant to be self-filled) — including their own `work_authorization_type`/`work_authorization_expiry_date` **claim** (e.g. "I have an Austrian passport", "my permit expires on X"). But `status` and `work_authorization_status` are still stripped out unless the requester has `users.manage`, so a worker can never self-approve their own work authorization or activate their own account — an admin still has to look at the uploaded passport/permit document and set `work_authorization_status` themselves; `WorkerEligibility` gates on that status alone, never on the type/expiry claim.
- `EmploymentContractController::index()` moved out of the `users.manage`-only route group — a worker needs to see their own contract history (to know what to sign), checked self-or-admin inline instead.

## Shift assignment eligibility (see the Shift module)

Only a worker with `Worker.status = active`, valid/not-required work authorization, an `active` `CompanyWorker.status`, and at least one currently-active `EmploymentContract` (`EmploymentContract::isCurrentlyActive()`) can actually be assigned to a Shift — enforced in Shift's `AssignmentController`, not here (Shift already depends on Employee for qualification/branch checks, so this is a natural extension of that existing dependency).

## The invite-by-email flow — this is now the primary way a worker gets an account

An admin/dispatcher only ever types an **email address** (`POST /api/workers/invite`, gated by `shifts.dispatch` — both roles can invite, matching how both already work with shifts). Everything else is filled in by the worker themselves:

1. `WorkerInvitationController::store()` creates the `User` (placeholder name = the email's local part, an unusable random password), an empty `Worker`, and a `CompanyWorker` with `status: invited` and a random `invitation_token` (expires in 7 days), then emails a link built from `config('employee.worker_portal_url')` + `?token=...&company=...`.
2. The worker opens that link — `GET /api/invitations/{token}` (public, no auth) lets a frontend show "You've been invited to join {company}" before they commit to anything.
3. `POST /api/invitations/{token}/accept` (public, no auth) — the worker sets only a **password**. Flips both `Worker.status` and `CompanyWorker.status` to `pending` (an admin still needs to actually set up their contract — see the status lifecycle above), clears the invitation token, and returns a fresh Sanctum token so they're immediately signed in.

**Why accept only asks for a password**: name and phone used to be collected here too, duplicating what the worker would fill in again moments later on their own Profile (`PersonalDetailsForm.vue` in worker-portal — `first_name`/`last_name` on `Worker`, `phone` on `User` via `PUT /api/auth/me`). `User.name` keeps its email-prefix placeholder from `store()` until they actually fill in Personal details — at that point, `PersonalDetailsForm.vue` updates `User.name` too (derived from first/last name), not just `Worker.first_name`/`last_name`, so the placeholder gets replaced with their real name for good rather than lingering forever.

**Why the link includes `company=` alongside `token=`**: every API call in this project needs to know which tenant's subdomain to hit (`{company-code}.crewflow.localhost/api/...` — see `Modules/Tenancy/README.md` and the admin panel's `buildBaseUrl()`). A bare token alone wouldn't tell the worker-portal frontend which company's API to call before it's even authenticated — so the company code rides along in the same link, and is also returned from `GET /api/invitations/{token}` as a cross-check.

The older "admin types everything by hand" flow (the admin panel's `CreateWorkerView`, hitting `POST /api/auth/register` directly) still works — useful for e.g. importing existing employee data — but is no longer the primary path a new worker is expected to go through.

## Reactivating a worker who left

Inviting the same email twice normally fails outright (`email` is `unique:users`) — there was no way to bring back a worker whose `CompanyWorker.status` had been set to `inactive`/`blocked` without either a raw "already taken" error or losing their entire history to a workaround. Now `WorkerInvitationController::store()` checks for exactly this case *before* running that validation: if the email belongs to a `User` with a `Worker`/`CompanyWorker` whose status is `inactive` or `blocked`, it returns `409` with `errors: { reactivatable: true, user_id, current_status }` instead of a plain `422` — a distinct, structured response the frontend can detect and offer "Reactivate them instead?" on, rather than a dead end (see `InviteWorkerView.vue` in the admin panel).

`POST /api/workers/{user}/reactivate` is the explicit confirmation step — deliberately separate from `store()` auto-reactivating on a bare retry, since that would let a plain re-invite accidentally resurrect someone a different admin deliberately deactivated. It resets `CompanyWorker.status` to `invited` and resends the invitation email (both `store()` and `reactivate()` share this through a private `sendInvitation()` helper) — that's *all* it touches. `Worker` itself, every document, and the full contract history are completely untouched, so a returning worker picks up right where they left off once they set a new password. `Worker.status` isn't touched by `reactivate()` either — `accept()` (entirely unchanged) sets it back to `pending` once they actually complete the new invitation, exactly the same code path as any other accept, reactivation or not.

## Required questions

A custom question marked `is_required` used to be only a red asterisk: nothing checked it, anywhere. `CustomFieldAnswerController::sync()` now rejects a save in which an **active** required question has no real answer, with a 422 whose message is "<label> is required." attached to that answer's own `answers.N.value` — so any client can show it next to the right field (worker-portal's form also checks first, so the person is told before anything is sent).

What counts as "no answer": null, empty or whitespace-only text; a `multi_select` with nothing ticked (stored as the JSON array `"[]"`, which is a non-empty string, so it's decoded and checked). **`0` is a real answer** — the check is explicit rather than PHP's `empty()`, which treats `"0"` as empty. A `boolean` is never blank: an unticked box is still an answer, and the form can't submit one without a value anyway (so a required boolean can't be used as "must tick to accept" — that would need its own rule).

Two deliberate limits. It's checked **per submitted answer**, not across every required question the company has: Personal details and Skills each send only their own category's questions through this same endpoint, and a blank required skill must not stop someone saving their personal details. And a **disabled** question is never enforced — it isn't shown to workers, so it can't be answered. A client that leaves a required question out of the request entirely isn't caught (worker-portal always sends every field in its category). An answer already stored blank for a question that has since become required isn't touched, but that worker can't save that section again until they answer it.

## Work authorization expiry

A worker's `work_authorization_expiry_date` matters even when `work_authorization_status` is `not_required` — an EU/EEA/Swiss/Austrian citizen needs no visa, but their passport/ID still expires and needs renewing, so `PersonalDetailsForm.vue` in worker-portal now asks that citizen for that date too, not just a visa-holder. That form only ever submits `work_authorization_type`/`work_authorization_expiry_date` as the worker's own **claim** — `work_authorization_status` itself stays admin-only (`WorkerController::update()` strips it from self-updates), so nothing here becomes authoritative until an admin actually looks at the uploaded passport/permit document and sets status themselves.

**Changing the claim withdraws the confirmation.** If a worker's own request changes `work_authorization_type` or `work_authorization_expiry_date` to something different from what's stored, `WorkerController::update()` sends `work_authorization_status` back to `pending` — whatever it was (`valid`, `not_required`, `expired`, `rejected`) — so an admin has to confirm the new details again, and until then the worker isn't assignable (`WorkerEligibility` needs `valid`/`not_required`). Without this, a worker an admin had verified against an old passport could move the expiry date years ahead and stay assignable on a date nobody had checked. Re-sending the **same** values changes nothing, which matters because the profile form sends type and expiry on every save whatever the person actually edited: `changesWorkAuthorizationClaim()` compares only keys that are present, treats null / empty / whitespace as the same "not set", and compares a date as a calendar day however the client formatted it (so `2026-10-23` and `2026-10-23T00:00:00.000000Z` are equal). An admin's own edits never reset it — they set the status explicitly. Worker-portal's profile form shows the new status straight from the save response and says why; its Home tab shows a "waiting for admin confirmation" notice whenever the status is pending and there's something on file to confirm.

**Telling the reviewer WHY it's pending.** "Pending" is also what a brand-new worker shows, so the withdrawal above would be invisible in the admin panel. When a confirmation is actually withdrawn, `workers.work_authorization_change` (JSON, nullable) records `{ at, previous: { status, type, expiry_date } }` — when, and what the admin had last confirmed. admin-panel shows it as a **"Changed by worker"** badge on the Workers cards (hover: the day and the old values), a note at the top of the profile's Work authorization card, and the **"Documents changed by worker"** filter (`?work_authorization_changed=1`) is the review queue. Rules, all in `WorkerController::update()`: it's written only when a confirmation is withdrawn; a further edit while already waiting keeps the **original** `previous` (what the admin last saw) and only refreshes `at`; a worker's very first claim (nothing was ever confirmed) records nothing; and it's cleared when an admin changes the status — judged by the status actually *differing* from what's stored, because admin-panel sends the whole worker, status included, on every save, so "the key was present" would wipe it whenever an admin merely fixed a typo. `WorkerRequest` has no rule for it, so no client — worker or admin — can write or clear it through the API.

**An expiry date is valid through the end of that day.** A document "expiring on the 23rd" is still good on the 23rd and is refused from the 24th. `WorkerEligibility` and `WorkerExpiringDocumentResource.is_expired` used to use `isPast()`, which on a date-only value is true from 00:00:01 *of the expiry day itself* — so the directory's `?eligible=1` filter (which already used `>= today`) listed a worker as assignable whom the Assign button then refused. They now use `lt(today())`, the same rule the filter and the `workers:expire-authorizations` command already followed.

Two places use the expiry date once it's on file:
- **`WorkerEligibility::isAssignable()`** (Shift module) — refuses to assign a worker whose expiry date has already passed, *independent of* what `work_authorization_status` currently says. This is a safety net: an admin can set status to `valid` today and simply forget to revisit it the day the document actually lapses. This blocks the admin's own "Assign" action on the Shifts page exactly the same way it blocks anyone else — `AssignmentController::store()` calls this same check, no separate admin-side bypass exists.
- **`GET /api/workers/expiring-documents`** — every worker whose expiry date is already past or due within 30 days, most urgent first. This is a plain pull the admin dashboard shows on every login, not a push — no email/notification is sent by this pass. `WorkerDirectoryController::index()`'s `?eligible=1` filter was also updated to match `WorkerEligibility` exactly (it previously didn't check expiry at all, only status).

**`workers:expire-authorizations`** (an Artisan command, `Console/Commands/ExpireWorkAuthorizations.php`) closes the remaining gap: the safety net above stops an *expired* worker from being assigned, but their `work_authorization_status` column itself would otherwise just sit at `valid` forever — invisible to the Workers page's own status filter, since that filter (see below) reads the stored column, not a live date comparison. This command flips `valid` to `expired` the moment the date has passed, across every tenant (`tenancy()->runForMultiple(null, ...)`), and is scheduled daily from `EmployeeServiceProvider::registerSchedule()` — registered there rather than the core app's `routes/console.php` so this module stays self-contained (installing/removing it is a single directory swap, no edit needed outside `Modules/Employee`). It deliberately writes `expired`, not `pending` — `pending` already means something different (never yet reviewed at all) and conflating the two would make either filter less useful. `Worker.status` (the *employment* status) is untouched — a lapsed document doesn't take someone off the roster, it just makes them unassignable until it's renewed and re-confirmed.

For this command to actually run on a schedule (not just when invoked manually), the server needs `* * * * * php artisan schedule:run` in its system crontab — standard for any Laravel app's scheduler, not specific to this command. Nothing in this pass sets that up; it's an infrastructure step outside the codebase, worth calling out because a working command with no schedule:run entry is silently a no-op.

`WorkerDirectoryController::index()` now also accepts `?work_authorization_status=`, so `expired` (or `pending`, `valid`, etc.) is filterable directly alongside every other search/filter this directory already supports (branch, qualification, availability, ...) — not only visible on the separate expiring-documents dashboard list. `WorkerDirectoryResource` now also exposes `work_authorization_type`/`work_authorization_expiry_date` on every row (previously only `work_authorization_status`), so a filtered list actually shows the date/type an admin filtered for, not just the status.

## Contract expiry — the same stale-status problem, one layer down

`EmploymentContract.status` has exactly the same gap `work_authorization_status` had: `isCurrentlyActive()` (used by `WorkerEligibility`) already checks the actual `end_date` against today, not just the stored `status` column, so assignment safety was never at risk from a contract sitting at `status: active` past its own end date. But that stale `active` label is what the admin's own Contracts table (on a worker's profile) shows, since it displays the raw column — a lapsed contract looks identical to a genuinely active one until someone actually tries and fails to assign that worker.

**`contracts:expire`** (`Console/Commands/ExpireContracts.php`) closes this the same way: flips `status` from `active` to `expired` for every contract whose `end_date` has passed, across every tenant, scheduled daily right alongside `workers:expire-authorizations` in the same `EmployeeServiceProvider::registerSchedule()` call — same crontab requirement applies (see above). A permanent contract (`end_date IS NULL`) is never touched, since there's nothing to expire.

## Dated availability

`worker_availabilities` holds two kinds of row, told apart by the nullable `date` column:

- **Weekly template** (`date` NULL) — "every Tuesday 18:00–22:00", the original meaning. Written by `POST /availability` (admin-panel's create-worker form still uses it); that endpoint replaces **only** template rows now — before dated rows existed it deleted every row the worker had, which would silently erase weeks of dated availability the next time anything posted a template.
- **Dated** (`date` set) — "available on 2026-10-06, 18:00–22:00". `day_of_week` is still filled in (that date's weekday), so day-of-week queries work on both kinds.

`POST /availability/weeks` is what worker-portal's "Save → repeat?" prompt calls. The worker edits one week; the request carries that week's pattern (`slots`, for the Monday `week_start`) and a `repeat`:

| `repeat.mode` | covers |
|---|---|
| `none` | just that week (Monday–Sunday) |
| `weeks` + `count` (1–52) | `count` whole weeks |
| `months` + `count` (1–12) | `count` calendar months later, minus a day — no day-of-month overflow (Jan 31 + 1 month is Feb 28/29) |
| `until` + date | exactly through that date; may end mid-week, and that last week is then only partly written |

The pattern is expanded into **one dated row per matching day** across the span (`AvailabilityRepeat::endDate()` computes the last date; worker-portal's `src/utils/availabilityDates.js` mirrors it for the preview line — keep the two in step), after first deleting every dated row the worker already had inside that span, in one transaction. So a repeat **replaces** those dates rather than stacking on top of them, and an empty `slots` clears them — which is also how a worker books time off ("not available for the next 3 weeks"). Template rows, and dates outside the span, are never touched.

**Why rows, not a stored recurrence rule.** A rule ("every Tuesday until March") means every later edit has to answer "this week only, or the whole series?" and split the rule to match. Writing the dates out makes each week independent: editing one week just rewrites that week, with nothing to split. The cost is row count — 4 months of a 5-slot week is about 85 rows — which is small next to the complexity it avoids.

**Booked hours can't be removed.** An hour a shift is already booked into stays available no matter what a save asks for — a worker can't un-offer time they've been committed to, even if the booking is weeks away. `syncWeeks()` asks a `ReservedTimeProvider` (`Contracts/ReservedTimeProvider.php`) for the worker's booked segments across the span and merges them back into the rows it writes (`AvailabilityIntervals::merge()`), so a pattern that leaves them out, or a repeat that sweeps over weeks the worker isn't looking at, still keeps them. The response's `reserved_kept` counts the bookings that needed rescuing. Rather than rejecting the whole save, they're kept: a repeat across four weeks shouldn't fail outright because one Tuesday in week three has a shift on it.

**Which clock "a booking at 19:00" is on.** The grid is in the worker's local wall-clock hours. The Shift module compares a shift's times *as stored*, and admin-panel sends the `datetime-local` value raw (`"2026-10-14T19:00"`, no timezone), which Laravel stores exactly as typed in `APP_TIMEZONE`. But the API then serialises every date as a **UTC** instant (`…Z`) and the browser converts that back to its local time. So the shift reads 19:00 on screen, in the database and in the grid's lock only when `APP_TIMEZONE` is the timezone people type and see times in; with the default `UTC` and a Vienna browser, a shift typed 19:00 is *displayed* 21:00 (UTC+2 in summer) while the lock stays at 19:00. That setting is one value for the whole application — fine while every company is in one timezone, but a company in another country would need a per-company timezone. (The Notification module's 24h/1h reminders and the scheduled commands read the same setting.)

Employee itself has no idea what a "booking" is. That's the Shift module's `Assignment`, and Shift already depends on Employee (`WorkerEligibility` reads `Worker`), so importing Shift's models here would make the two depend on each other. Instead Employee defines the contract and registers `NullReservedTimeProvider` as the default with `bindIf()`; Shift implements it (`Shift/app/Services/ReservedTimes.php`) and binds it with a plain `bind()` in its own provider — the same "observe from outside" direction as Chat and Notification. `bindIf` on one side and `bind` on the other means module registration order doesn't matter.

Limits (validated in `WorkerAvailabilityWeekRequest`): `week_start` must be a Monday and not before the current week; a span can't exceed 366 days. Past weeks can't be edited.

The dispatcher directory only ships the next 14 days of dated rows per worker (plus template rows), not everything saved — see `WorkerDirectoryController::index()`.

## Custom fields — why companies need configurable questions, not hardcoded columns

Different companies need different questions on a worker's profile — one asks about a manual-vs-automatic driving license, another doesn't care but wants a different question instead. Hardcoding columns for every possible question doesn't scale and would need a migration every time a company wants something new. Three tables handle this instead, deliberately kept separate because they answer different needs:

- **`CustomFieldDefinition`** — a company-defined question: `category` (`personal_info`, `address`, `bank` or `skill` — the Profile section the question is shown in: under the built-in Personal details / Address / Bank details form, or in Skills. `personal_info` is the original name for Personal details, kept so existing rows need no migration; an admin can move a question to another section later and answers stay attached), `key` (a stable slug, e.g. `"shoe_size"` — renaming the `label` later never orphans existing answers), `label`, `field_type` (`text`/`number`/`boolean`/`select`/`multi_select`/`date` — tells the frontend which input widget to render; `select` is a dropdown, one answer — `multi_select` is a checkbox list, any number of answers, e.g. "which grade levels do you teach?" answered with several at once), `options` (JSON array, used when `field_type` is `select` or `multi_select`), `is_required` (**enforced** — see "Required questions" below), `sort_order`, `is_active` (soft-disable, not delete — keeps existing answers intact if a company stops asking something).
- **`CustomFieldAnswer`** — one worker's answer to one definition. Everything stored as `text` regardless of `field_type` (a boolean becomes `"true"`/`"false"`, a number its string form, a `multi_select` a JSON-encoded array string e.g. `'["middle_school","high_school"]'`) — simpler than a differently-typed column per `field_type`, and the frontend already knows how to parse/render each type from the definition it's answering.
- **`CustomDocumentType`** — deliberately **not** part of the same system. A document "answer" is a file, not a piece of text, so it doesn't fit the definition/answer pattern above — this is just a company-added `{category, key, label}` triple that extends (never replaces) the fixed baseline list already in `WorkerDocumentController`. `WorkerDocumentController::store()`'s validation now accepts either list.
- **`DisabledDocumentType`** — the other direction: the built-in baseline lives in a PHP constant, so a company that doesn't want, say, `driving_license` or `meldezettel` records it as a row here (`key`, unique) rather than editing the constant. No row = shown, which is why every company starts with all of them. `GET /documents/types` leaves hidden keys out for workers and `allowedDocumentTypes()` rejects uploads of them; an admin still gets the full list (flagged `is_active: false`) so they can switch one back on and so older uploads still sort into a section. Nothing already uploaded is touched. Nothing else in the system depends on a particular built-in type existing — work authorization is judged from the worker's own record, and an admin simply looks at whatever passport/permit upload there is — so a company can hide all of them and add its own. Needs `tenants:migrate`.

## Two kinds of documents — `personal` vs `work`, and neither one is the contract

Every document type (fixed or custom) has a `category`:

- **`personal`** — general identity documents (photo, passport, ID card, bank card, resume, driving license, proof of address, etc.) — not tied to any specific job. Shown under the worker portal's **My info** accordion.
- **`work`** — job/event-related uploads (e.g. a timesheet, an event-specific certificate) — tied to actual work performed. Shown under the top-level **Documents** section, alongside (but distinct from) employment contracts.

**Employment contracts are a separate concept from either of these** — `EmploymentContract` (see above) isn't a `WorkerDocument` at all; it's its own table with its own lifecycle. A contract that requires the worker's own online signature/confirmation before a shift can be assigned to them is a planned capability, not yet built — see the Shift module's `WorkerEligibility` for the current (admin-set-status-only) eligibility rule this will eventually extend.

## Install

1. Place this folder at `Modules/Employee`, `php artisan module:enable Employee`, `composer dump-autoload`.
2. Depends on **Authentication** (`User`) and **Organization** (`Branch`) — install those first.
3. File storage note (documents) and migration-loading note: same reasoning as every tenant-scoped module — see Authentication's README.
4. Set `WORKER_PORTAL_URL` in `.env` once the worker-facing portal exists (defaults to a `localhost:5174` placeholder otherwise).

## Permissions used (already seeded by Authorization)

- `users.manage` — edit a worker's personal record, employment relationship, or contracts (all financial/legal data)
- `qualifications.manage` — grant/revoke qualifications, manage the qualification catalog
- `documents.review` — review uploaded documents
- `shifts.dispatch` — use the `/api/workers` directory, and invite a new worker by email (see Shift's own README for the underlying permission philosophy)

## The qualification-granting rule (important, matches the business-model doc)

A `WorkerQualification` is only ever created two ways: (1) an admin grants it directly (`source: company_granted`), or (2) an admin approves a reviewed document and links it (`source: document_verified`). **Never automatic** — uploading a document alone never grants anything by itself.

## Endpoints

```
GET    /api/users/{user}/worker                                                              (self or users.manage)
PUT    /api/users/{user}/worker            { first_name?, last_name?, date_of_birth?, gender?, marital_status?, nationality?, native_language?, social_security_number?, german_language_level?, languages_spoken?, street?, house_number?, postal_code?, city?, country?, residence_type?, bank_name?, bank_account_holder_name?, iban?, bic?, status?, work_authorization_status?, work_authorization_type?, work_authorization_expiry_date? }   (self — status/work_authorization_* fields silently ignored unless users.manage)

GET    /api/users/{user}/employment                                                           [users.manage]
PUT    /api/users/{user}/employment        { employee_number?, home_branch_id?, works_night_shifts?, status?, joined_at?, left_at? }   [users.manage]

GET    /api/users/{user}/contracts                                                             (self or users.manage)
POST   /api/users/{user}/contracts         multipart: { contract_type, work_time_model, is_marginal?, weekly_hours?, event_id?, start_date, end_date?, contract_number?, notes?, file? }   [users.manage]
PUT    /api/users/{user}/contracts/{contract}   multipart (use _method=PUT), same fields          [users.manage]
GET    /api/users/{user}/contracts/{contract}/download                                         (self or users.manage)
POST   /api/users/{user}/contracts/{contract}/sign                                             (self ONLY — never admin; only valid while status=pending_signature)

GET    /api/users/{user}/qualifications — **self, users.manage, shifts.dispatch or qualifications.manage only** (403 otherwise; same gap as availability)
POST   /api/users/{user}/qualifications         { qualification_id }                        [qualifications.manage]
DELETE /api/users/{user}/qualifications/{workerQualification}                                [qualifications.manage]

GET    /api/users/{user}/availability                   the weekly TEMPLATE rows (date: null) only; ?from=YYYY-MM-DD[&to=YYYY-MM-DD] instead returns the dated rows in that inclusive range (to defaults to from) — what worker-portal's weekly grid loads — **self, users.manage or shifts.dispatch only** (403 otherwise; it used to be open to any logged-in user)
POST   /api/users/{user}/availability           { slots: [{ day_of_week, start_time, end_time }, ...] }  (full replace; self or users.manage — an empty `slots: []` is valid and clears the whole week; a slot running to midnight is stored as end_time 23:59, since `H:i` has no 24:00, and a slot can't itself cross midnight — an overnight stretch is two slots, one per day. Used by worker-portal's weekly availability grid)
POST   /api/users/{user}/availability/weeks     { week_start: 'YYYY-MM-DD' (a Monday), slots: [{ day_of_week, start_time, end_time }, ...], repeat: { mode: 'none'|'weeks'|'months'|'until', count?, until? } }  (self or users.manage) — saves one week's pattern and copies it forward; see "Dated availability" below
GET    /api/users/{user}/availability/reserved?from=YYYY-MM-DD[&to=YYYY-MM-DD]   the worker's booked hours in that inclusive range, as { date, start_time, end_time, label } segments — what worker-portal's grid locks and what the admin-panel Workers popup shows as "Booked" (self, users.manage or shifts.dispatch — read only)

GET    /api/documents                           a worker's own upload history
GET    /api/documents/types                     ?category=personal|work   the fixed baseline document types, each with its category and `is_active` (merge with custom-document-types below for the full list). A worker only gets the ones the company hasn't hidden; users.manage gets all, hidden ones flagged `is_active: false`
PUT    /api/documents/types/{key}               { is_active }   hide/show ONE built-in type for this company (users.manage)
PUT    /api/documents/types                     { category: personal|work, is_active }   hide/show every built-in type in a category at once (users.manage)
POST   /api/documents                           multipart: { document_type: see GET /api/documents/types + /api/custom-document-types for the full current list, file, document_number?, issued_at?, visa_type?, expires_at? }
GET    /api/documents/{document}/download       (owner or documents.review)

GET    /api/documents/pending                                                                [documents.review]
GET    /api/users/{user}/documents                    a specific worker's full document list (not just pending) — what an admin uses on that worker's detail page   [documents.review]
POST   /api/documents/{document}/review         { decision: approved|rejected, rejection_reason?, qualification_id? }   [documents.review]

GET    /api/custom-fields                       ?category=personal_info|address|bank|skill   (active only unless users.manage; omit to list every section)
POST   /api/custom-fields                       { category, key, label, field_type, options?, is_required?, sort_order? }   [users.manage]
PUT    /api/custom-fields/{customField}                                                       [users.manage]
DELETE /api/custom-fields/{customField}         permanent — cascades to every worker's answer to it; prefer PUT { is_active: false } unless that's genuinely wanted   [users.manage]

GET    /api/custom-document-types                ?category=personal|work   (active only unless users.manage)
POST   /api/custom-document-types               { category, key, label, sort_order? }        [users.manage]
PUT    /api/custom-document-types/{documentType}                                               [users.manage]
DELETE /api/custom-document-types/{documentType}   permanent, but safe — doesn't touch already-uploaded files/records   [users.manage]

GET    /api/users/{user}/custom-field-answers                                                  (self or users.manage)
POST   /api/users/{user}/custom-field-answers   { answers: [{ custom_field_definition_id, value }, ...] }   (full replace; self or users.manage) — an active `is_required` question can't be saved blank (422 "<label> is required." on that answer's own `answers.N.value`)

GET    /api/workers                             ?search=&qualification_id=&branch_id=&contract_type=&work_time_model=&night_shift=1&eligible=1&day_of_week=&time=&work_authorization_status=   now also returns work_authorization_type/expiry_date on every row   [shifts.dispatch]; `work_authorization_changed=1` is the review queue — workers who changed a confirmed document and are still waiting for an admin (see "Changing the claim withdraws the confirmation")
GET    /api/workers/expiring-documents          every worker whose work_authorization_expiry_date is already past or within 30 days, most urgent first — powers the admin dashboard's expiring-documents list (see "Work authorization expiry" below)   [users.manage]

POST   /api/workers/invite                      { email }   returns 409 with errors: { reactivatable: true, user_id, current_status } instead of a plain validation error when the email belongs to an inactive/blocked worker — see "Reactivating a worker who left" below   [shifts.dispatch]
POST   /api/workers/{user}/reactivate                       explicit confirmation after that 409 — resets CompanyWorker to invited and resends the email; everything else about the worker (Worker, documents, contract history) is untouched   [shifts.dispatch]
GET    /api/invitations/{token}                 (public)
POST   /api/invitations/{token}/accept          { password, password_confirmation }   (public — name/phone deliberately not asked here anymore, filled in later from the worker's own Profile instead; see "Why accept only asks for a password" below)
```

## The `/api/workers` directory (dispatcher-facing, not the same thing as `/api/users`)

Authentication's `GET /api/users` (gated by `users.manage`) is an access-control tool — who exists, what roles do they have. `GET /api/workers` here is a *different* concern: finding the right person to staff a shift. It's gated by `shifts.dispatch` instead, specifically so a **Dispatcher** (not just Company Admin) can use it. Supports filtering by any combination of:

- `search` — matches name, email, personnel number, or employee number
- `qualification_id` — only workers holding that qualification
- `branch_id` — only workers whose home branch matches
- `contract_type` / `work_time_model` — only workers with an *active* contract matching
- `night_shift=1` — only workers who've declared `works_night_shifts`
- `eligible=1` — only workers actually assignable right now (active status, valid work authorization, active employment relationship, active non-expired contract) — the exact same rule Shift's `AssignmentController` enforces
- `date` (`YYYY-MM-DD`) + `time` (`HH:MM`) — only workers available at that time **on that date**, through a dated row for exactly that date or a weekly template row for its weekday (both params required together). Preferred.
- `day_of_week` (0=Sunday..6=Saturday) + `time` (`HH:MM`) — the older form, kept for existing callers: a weekly template row, or a dated row on some *upcoming* date with that weekday (dated rows in the past are ignored, so last month's Tuesdays don't match)

Returns each worker's personal record, employment relationship (including home branch name and a summary of their currently-active contract, if any), full qualification list, and full availability list in one call — avoids the N+1 problem of calling the per-user endpoints once per worker.

## Qualifications: expiry, category, who grants them

A `Qualification` is something the company recognises. Two optional settings on it:

- `category` — free-text grouping ("Food service", "Security") to keep a long list tidy.
- `requires_expiry` — `true` for an external credential that lapses (driving licence, first aid): granting it then needs a `valid_until` date. `false` for something held for good (a degree) — no date is stored.

A `WorkerQualification` (the grant) has `valid_until` (NULL = never expires), a free `note`, and `source` — `company_granted` (an admin grants it, e.g. after an in-house training) or `document_verified` (granted while approving an uploaded document; `PUT documents/{id}/review` takes the document's own `expires_at`, or an explicit `valid_until`, and refuses to approve a lapsing qualification with no date). "Valid until" is the last good day, inclusive.

An expired grant stays on the worker's record (so an admin can see it lapsed and renew it with `PUT users/{user}/qualifications/{id}`), but `WorkerQualification::scopeValidOn()` / `Worker::validQualifications()` stop it counting: the directory list and its qualification filter use today's date; shift visibility, Find workers and strict-policy assignment judge it on the **day the shift starts** (a licence that lapses before the shift doesn't count for it).

Endpoints: `POST/PUT/DELETE qualifications` (catalog), `POST users/{user}/qualifications` (`qualification_id`, `valid_until`, `note`), `PUT users/{user}/qualifications/{id}` (`valid_until`, `note`) — all `qualifications.manage`. `GET users/{user}/qualifications` (the worker themselves, or users.manage / shifts.dispatch / qualifications.manage) now returns `valid_until`, `is_expired`, `note`, `granted_by_name`, `category`, `requires_expiry`.

## Self-entered skills that lapse (a "valid until" on a custom question)

A skill the worker declares themselves — "Driving licence?" — can carry a date. Tick **has_expiry** on the custom question (`custom_field_definitions.has_expiry`) and the worker is asked for a "valid until" next to their answer; it is saved on the answer (`custom_field_answers.valid_until`). It is required when the answer is a real "yes" (boolean `true`, or any non-blank answer for other types) and cleared again when they change it to "no". The answers API returns `valid_until` and `is_expired`; the admin sees "Valid until …" / "Expired …" beside the answer. This is the worker's own claim, shown for information — it doesn't gate shifts. A verified credential the company stands behind is a Qualification (see above), which does.

## One catalog, two ways to record a skill, and internal-only ones

`qualifications` is the single place a company defines a skill. Per qualification:

- `filled_by` — `company` (an admin grants it, after a training or after checking a certificate) or `worker` (the worker declares it in their own Skills section: "Driving licence — yes, valid until …"). The worker's form is `PUT users/{user}/qualifications` with `declarations: [{qualification_id, has, valid_until}]`; only worker-filled qualifications are accepted, and a grant the company already made (or verified from a document) is left alone.
- `requires_verification` (worker-filled) — when true the worker's claim is stored with `is_verified = false` and is only information: `scopeValidOn()` / `isValidOn()` require `is_verified`, so it does not count for shift visibility, Find workers or strict assignment until an admin verifies it (`POST users/{user}/qualifications/{id}/verify`, or approving a document linked to that qualification). A new claim or a new valid-until date starts it again. Turning the setting off on the qualification makes the waiting claims count at once.
- `visible_to_worker` (company-filled) — false = **internal only**. The worker's own `GET users/{user}/qualifications` leaves it out, `GET qualifications` (the catalog) returns a worker only the worker-filled ones, and a shift position's `required_qualifications` omits it for anyone without `shifts.dispatch`. Staff (`users.manage`, `shifts.dispatch`, `qualifications.manage`) see everything. A worker-filled qualification is always visible to them.

`WorkerQualification.source` is `company_granted`, `document_verified` or `self_declared`.

## Custom fields are the one place for skills — and may be internal-only

The admin panel and worker portal no longer have a separate Qualifications page or section: a company defines its skills as **custom questions** (category *Skills*) and that is the only place to manage them. The `qualifications` / `worker_qualifications` tables and their endpoints are still there (the Shift module's requirement checks read them), but nothing in the UIs edits them any more.

`custom_field_definitions.visible_to_worker` (boolean, default true) decides who sees a question:

- **true** — the worker sees it on their own profile and answers it (as before).
- **false = internal only** — the worker never sees the question or the answer. It is filtered out at the API level, not just hidden in the UI: `GET custom-field-definitions` and `GET users/{user}/custom-field-answers` leave it out for anyone without `users.manage`, and a worker who POSTs an answer for one is ignored. Staff with `users.manage` see everything and can fill an internal answer in on the worker's behalf (`POST users/{user}/custom-field-answers`, the same endpoint the worker uses for themselves). In the admin panel that is the **Edit** link next to an *Internal* skill on the worker's Skills tab.

Migration: `2024_05_12_000001_add_visibility_to_custom_fields` — run `php artisan tenants:migrate`.
