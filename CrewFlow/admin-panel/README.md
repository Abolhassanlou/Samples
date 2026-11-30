# CrewFlow Admin Panel (Vue 3 SPA)

The Company Admin/Dispatcher-facing web app. Talks to `crewflow`'s tenant API (`{company-code}.crewflow.localhost:8000/api`).

## What's here so far

- **Login flow**: `LoginView` → `useAuthStore` (Pinia, persisted to `localStorage`) → `DashboardView`.
- **Workers** (`/workers`): the dispatcher-facing search directory — find who's qualified, in the right branch, and free at a given day/time, for staffing a shift. Distinct from Users below: any Dispatcher can use this, not just Company Admin.
- **Invite worker** (`/workers/invite`) — the primary path now: an admin/dispatcher provides only an email; the worker sets their own name/phone/password via the link they receive. Just calls `POST /api/workers/invite`.
- **Add worker** (`/workers/new`) — the older manual flow (still linked from the invite page, for e.g. importing existing employee data): creates the account and *personal* record only (no contract) — chains `POST /api/auth/register` → `PUT /api/users/{user}/worker` → `PUT /api/users/{user}/employment` → qualifications/availability. Redirects to the worker's detail page afterward.
- **Worker detail** (`/workers/:userId`): the personal record, employment relationship, and full contract history for one worker, plus a form to add a new contract. An amber **Availability** button in the header (on every tab) opens the same one-week popup the Workers list uses (`WorkerWeekModal`); since this page isn't a directory row, the popup fetches the worker's weekly template and qualifications itself. Deliberately a separate page from "Add worker" — a worker isn't defined by a contract, and can have several over time (see the Employee module's README for the full `Worker`/`CompanyWorker`/`EmploymentContract` rationale).
- **Users** (`/users`): lists every registered user and lets an admin grant/revoke roles. This is an access-control tool, not a staffing tool — see Workers instead for "who can I assign to this shift".
- **Roles** (`/roles`): manage roles themselves — create a role, edit its permissions, delete non-system roles.
- **Custom Fields** (`/custom-fields`): define the company-configurable questions and document types (Personal / Work) workers see and fill in on their own profile — see the Employee module's README for the full `CustomFieldDefinition`/`CustomFieldAnswer`/`CustomDocumentType` system this drives. Four tabs, each listing existing items with an enable/disable toggle plus a form to add a new one.
- **Shifts** (`/shifts`): create standalone shifts (title, branch, timing, headcount, rate, qualification policy), see the existing list, and manage each one — Modify (inline edit form), Disable/Enable (toggles `status` between `cancelled`/`open` — keeps history, just stops it showing as available work), Delete (permanent — also removes every interest/assignment tied to it; confirmed via a warning dialog first), and **Applicants** (a separate inline panel — who's expressed interest, with an Assign button that converts interest into a real assignment; who's already assigned/confirmed, with a Remove button that cancels the assignment directly — no worker approval needed, since the dispatcher is the one acting; confirmed via a dialog first). Deliberately the simplest possible slice for now — no Event grouping, no named `ShiftPosition` roles, no per-position qualification requirements. Those are planned as separate, incremental additions on top of this same page, not built yet.

Split Users into two separate pages (rather than one combined page) specifically so the list stays usable once a company has a large roster — the Roles panel doesn't get pushed down the page by a long user table. All talk directly to existing backend endpoints.

Everything else (shifts, events, etc.) comes next.

## Note on the Worker / CompanyWorker / EmploymentContract split

A worker's contract terms are not a permanent attribute of the person — someone might be `Geringfügig` today and sign a different contract months later. So the frontend mirrors the backend's three-layer split exactly:

- **Worker** — personal facts (name, DOB, address) + work authorization. Edited on the worker detail page's left panel.
- **CompanyWorker** — the employment relationship (status, branch, employee number, night-shift preference). Edited on the right panel.
- **EmploymentContract** — full contract history, many rows per worker over time. Its own section below, with a "+ New contract" form and a table of every past/current contract.

`contract_type` has 3 values (`employment_contract`/`free_service_contract`/`work_contract`, shown with their German labels), `work_time_model` has 3 (`full_time`/`part_time`/`casual`), and `is_marginal` (Geringfügig) is its own checkbox — deliberately independent of `work_time_model`, since a worker can be both `part_time` and marginal at once. There's no duration dropdown — permanent vs. fixed-term is shown/derived from whether `end_date` is set (`is_permanent` comes pre-computed from the API).

## Note on "night shift" preference

`works_night_shifts` lives on the employment relationship (`CompanyWorker`), not the worker's personal record — declared explicitly, not inferred from availability time ranges. A dispatcher assigning a night shift needs a direct, filterable yes/no (the Workers page's "Works night shifts" filter), not to reason about which of a worker's availability slots happen to cross midnight.

## Note on the "Assignable right now" filter

The Workers page's `eligible=1` filter matches the exact rule Shift's `AssignmentController` enforces at assignment time: active `Worker.status`, valid/not-required work authorization, active `CompanyWorker.status`, and at least one currently-active contract. Useful for a dispatcher who wants to skip straight to "who can I actually assign today".

## Install

1. Bootstrap a fresh Vue 3 project (if you haven't already):
   ```bash
   cd ~/projects/Samples/CrewFlow
   npm create vue@latest
   # name: admin-panel, TypeScript: No, Router: Yes, Pinia: Yes, everything else: your call
   cd admin-panel
   npm install
   npm install axios
   ```
2. Extract this overlay's `src/` folder and `.env.example` into that fresh project — merges with (doesn't replace) the framework's own files. `src/App.vue` and `src/main.js` **will** be replaced (the fresh install's versions are near-empty anyway).
3. Copy `.env.example` to `.env` (adjust `VITE_API_ROOT_DOMAIN` if your local setup differs from `crewflow.localhost:8000`).
4. Run it:
   ```bash
   npm run dev
   ```

## How multi-tenancy works on the frontend

Every company has its own subdomain (e.g. `acme2024.crewflow.localhost:8000`) — there's no single shared API URL. The login form asks for **company code** in addition to email/password; `useAuthStore.login()` builds the tenant's base URL from it (`buildBaseUrl()` in `src/api/client.js`) and persists both the code and the token together, so every subsequent request knows which company's API to call.

## If you hit a CORS error

`crewflow`'s `config/cors.php` should already allow this by default (Laravel ships with `allowed_origins: ['*']` for `api/*`). If you've customized it, make sure `http://localhost:5173` (Vite's dev server) is allowed.

## Auth mechanism

Token-based (Sanctum personal access tokens via `Bearer` header), **not** cookie/CSRF SPA auth — matches how `crewflow`'s `AuthController::login()` already works (returns a plain-text token, no session/cookie dance needed). The token lives in `localStorage` via the Pinia store; there's no httpOnly-cookie protection against XSS token theft, which is an accepted tradeoff for this stage — revisit if this ever needs hardening for production.

## Structure

```
src/
  api/client.js         axios instance; base URL set per-request from the auth store's companyCode
  api/authorization.js  thin wrapper around the users/roles/permissions endpoints
  api/workers.js         thin wrapper around worker/employment/contract/directory/qualifications/branches/documents endpoints
  api/customFields.js    also has fetchWorkerAnswers() — a specific worker's skill/personal_info answers, for the Skills tab
  utils/customAnswers.js        how a worker's custom-question answers are read and shown (answers are stored as strings whatever the type: boolean "true"/"false", multi_select a JSON array) — answerFor/isAnswered/formatAnswer/visibleQuestions, shared by the Skills tab and Profile's Additional questions
  utils/workAuthorizationChange.js  wording for a worker's work_authorization_change record (when, and what the admin had confirmed before); dates read by their parts, never as a UTC instant
  api/passwordReset.js   requestPasswordReset()/resetPassword() — built on raw axios calls like api/invitations.js, since there's no session at this point either
  api/documentTypes.js   fetchDocumentTypes(category) — merges fixed baseline + company-added types, used to split a worker's documents into Personal vs Work sections
  stores/auth.js         Pinia store: companyCode, token, user, login()/logout(), persisted to localStorage
  router/index.js        route guard: redirects to /login when unauthenticated, and away from /login when already signed in
  components/layout/AppShell.vue  sidebar (with icons) + topbar wrapping every authenticated page
  views/LoginView.vue     the login screen — now with a "Forgot your password?" link
  views/ForgotPasswordView.vue   company code + email → sends a reset link (self-service — works for any user regardless of Worker/CompanyWorker status; see the Authentication module's README)
  views/ResetPasswordView.vue    the link that email opens — token/email/company all read from the URL query, sets a new password
  views/DashboardView.vue "Work authorization needs attention" — every worker whose passport/visa/ID expiry is already past or due within 30 days (users.manage only), each row linking straight to that worker's profile
  views/WorkersView.vue   dispatcher-facing worker search (qualification/branch/contract/work-authorization-status filters, and "available on this date at this time" — a date + time pair, since availability is dated). Results are a compact list, one row per worker: name + number, branch, and a single status pill — "Available" if the worker has any availability this week (weekly template or dated), otherwise "No availability". Small badges only where they matter: 🌙 night shifts, "Changed by worker" (hover for the day and what it said before; the "Documents changed by worker" checkbox filters to that review queue) and "Not assignable" (hover for why: employment not active, work authorization not valid/not required, no active contract). Clicking a row opens a popup (`components/WorkerWeekModal.vue`)
  components/WorkerWeekModal.vue   one worker, one week (Mon–Sun): each day's available slots (dashed "weekly" chips for the standing template, solid for dated rows), the hours already booked on shifts (amber, with the shift title), the worker's qualifications and contact line, and ‹ › (or the arrow keys) to step week by week, "This week" to jump back, Esc to close. Opens on the week of the date filter if one is set. Loads `GET /users/{id}/availability?from&to` and `/availability/reserved` independently, so if booked hours are refused for a role the availability still shows, with a note. A late answer for a week the user already left is ignored
  utils/workerWeek.js   the pure logic behind both: Monday-of-week and local-date keys (never `new Date('YYYY-MM-DD')`), `buildWeek`, `hasAvailabilityThisWeek`, `assignabilityIssues`
  views/CreateWorkerView.vue  account + personal record + employment relationship + qualifications + availability (NO contract — see below)
  views/InviteWorkerView.vue  email-only invite — if the email belongs to an inactive/blocked worker (backend returns 409 { reactivatable: true }), offers "Reactivate them" instead of a dead-end error; their Worker/documents/contract history are untouched by this
  views/WorkerDetailView.vue  one worker's full profile, organized into tabs (Profile / Employment / Skills / Documents / Contracts) instead of one long scroll: Profile (all fixed personal fields — gender, marital status, nationality, address, bank details, work authorization), Employment (the employment relationship), Skills (the worker's own answers to skill questions — read-only here, they edit from their own profile), Documents (split into Personal vs Work sections, matching the Employee module's category system — approve/reject, View opens inline in a new tab, Download saves as "{type}.{worker name}.{date}.{ext}" with the real extension pulled from file_path), Contracts (history/creation, same View/Download pattern). The Profile tab ends with a read-only "Additional questions" panel — the company's own questions for Personal details, Address and Bank details (`personal_info`/`address`/`bank`), grouped under a heading per section, with this worker's answers (the Skills tab does the same for `skill`). It's a separate panel on purpose: the "Save personal details" button above doesn't touch it, and the worker edits these from their own profile. Shown only when there's something to show; an active question is always listed, a switched-off one only if this worker had already answered it (tagged "disabled" — the directory returns every question to an admin, and a recorded answer shouldn't vanish because the question was turned off); a required question nobody has answered reads "Required — not answered yet". `GET custom-field-answers` returns the worker's answers for ALL categories, so one load serves both tabs.. The Profile tab's four groups (Personal details / Address / Bank details / Work authorization) are each their own tinted card (`.form-section`) with a bold ink heading and an amber accent bar (`.section-heading`), instead of one flat form with small grey subheadings — the inputs are white, which is what makes them stand out on the tint. The one Save button sits below all four and still saves them together. While a worker's changed document awaits review, the Work authorization card opens with an amber note — "Changed by the worker on <day>. Before: <type>, expires <date> (was <status>)" — that disappears when an admin changes the status (the server clears it on a real decision, not on every save, since this page sends the whole worker each time)
  views/UsersView.vue     user list + role assignment
  views/RolesView.vue     role/permission management
  views/CustomFieldsView.vue  company-configurable questions and document types. Questions are one "Questions" tab, listed under a heading per profile section; the add and Modify forms have a **Shown in** choice — Personal details, Address, Bank details or Skills (stored as the question's `category`; moving a question to another section keeps everyone's answers). Document types keep their Personal/Work tabs; there the built-in ones (photo, passport, …) can't be edited but each has a Hide/Show button, plus Hide all / Show all for the tab — hidden ones drop out of workers' lists and uploads, and existing files stay. — each item has Disable/Enable (soft, keeps history), Modify (inline edit form), and Delete (permanent — for a question, also deletes every worker's answer to it; confirmed via a warning dialog first)
  views/ShiftsView.vue        create/list standalone shifts (no Event/positions yet). The form has **Who fills it** — *Open* (workers apply, you pick) or *You assign* (the worker confirms; hidden from workers, tagged "You assign" in the list) — and **Required qualifications** (checkboxes from the company's qualification catalog; saved as the shift's requirements right after it's created, and diffed on Modify). **Find workers** on each row opens the candidates panel; creating a *You assign* shift opens it straight away
  components/ShiftCandidatesPanel.vue   "Find workers" for one shift — everyone assignable, grouped Available & qualified / Partly available / (collapsed) Not free, busy or missing a qualification, each with the free hours, qualification state, a "Busy: <shift>" chip and an Assign button; Assign is off, with a tooltip, for someone already on the shift or missing a requirement on a strict shift. From `GET /shifts/{id}/candidates`
  utils/shiftCandidates.js    the panel's wording and grouping — availability line ("Free for the whole shift" / "Free 16:00–18:00 — 2 h of 3 h"), qualification line, `groupCandidates`, `cannotAssignReason`
  api/shifts.js                fetchShifts()/createShift()/updateShift()
  views/ChatView.vue          two-column layout — a conversation list on the left ("+ New broadcast" above it), and on the right either an empty state, a thread view (reply to any existing conversation), or the broadcast composer. The list is an inbox (fetchConversations(true), i.e. ?inbox_only=1) — only conversations a worker has actually replied in, previewed/sorted by their message rather than the admin's own last word, so sending a broadcast never floods or reorders this list on its own; see the Chat module's README, "Admin inbox mode", for the full reasoning. A broadcast still awaiting any reply lives in Broadcast history instead, not here. The thread view also hides broadcast-origin messages older than 30 days by default (a small "📢 Announcement" tag marks the ones that do show, and a "Show announcements older than 30 days" button re-fetches with everything) — the admin is the sender of every broadcast, so their own view of each conversation accumulates the exact same clutter a worker's does; see the Chat module's README, "30-day rolling archive". The recipient checklist in the composer is filterable — branch/qualification/work-time-model/night-shift/eligible-now, the same filter set WorkersView offers, reused via the same fetchWorkers(filters) call rather than duplicated client-side; changing a filter re-queries and drops any selected worker no longer in the narrowed results. Sends as separate private threads, not a shared group — see the Chat module's README for why. Direct/group conversations aren't started here, only replied to — the Chat module leaves that to whichever flow first creates them (a worker messaging in, or the automatic per-Event chat once that's built)
  api/chats.js                 fetchConversations()/fetchMessages()/sendMessage()/startDirectConversation()/sendBroadcast()
  constants/countries.js      country list for Nationality/Country dropdowns
  constants/languages.js      language list for the Native language dropdown
  api/customFields.js     thin wrapper around the custom-fields/custom-document-types endpoints
  assets/main.css         design tokens (colors, fonts) shared globally
```

## Known simplification

The "Users" nav link is always visible regardless of the signed-in user's own permissions — if they lack `users.manage`, the page just shows an error banner (the API call gets a 403). Hiding the nav link itself based on `auth.permissions` is a reasonable next hardening step, not done yet.

## Qualifications

- **Qualifications** (sidebar): the company's catalog — name, category, description, and whether it *expires* (an external credential like a driving licence). Needs `qualifications.manage` to change.
- **Worker → Skills & qualifications**: the qualifications a worker holds with source, who granted them, valid-until and a note; grant (with a date when it expires), renew an expired one, or remove. The worker's own skill answers are below, unchanged.
- **New worker**: qualifications that expire ask for their valid-until date before the worker is created.

**Custom Fields → "Ask for a valid-until date"** on a question (e.g. a Skills question "Driving licence?"): the worker enters their answer and the date it lapses; the worker's Skills & qualifications tab shows "Valid until …" or "Expired …" beside it.

**Qualifications page — who records it:** each qualification is either assigned by the company or filled in by the worker (shown in their Skills section); a company one can be **internal only** (the worker never sees it), a worker one can **need your verification** before it counts for shifts. On a worker's Skills & qualifications tab, claims awaiting verification are flagged with a **Verify** button.
