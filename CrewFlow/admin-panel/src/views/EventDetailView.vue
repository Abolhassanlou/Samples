<script setup>
import { ref, computed, onMounted, watch, nextTick } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import AppShell from '@/components/layout/AppShell.vue'
import EventDaysPicker from '@/components/EventDaysPicker.vue'
import EventGroupsEditor from '@/components/EventGroupsEditor.vue'
import EventBlockEditor from '@/components/EventBlockEditor.vue'
import PolicyField from '@/components/PolicyField.vue'
import EventLocationFields from '@/components/EventLocationFields.vue'
import EventFilesPanel from '@/components/EventFilesPanel.vue'
import MapPreview from '@/components/MapPreview.vue'
import { fetchCompanySettings } from '@/api/companySettings'
import { blankPlace, placeFromEvent, placePayload, placeChanged, placeProblem } from '@/utils/eventPlace'
import ConfirmDialog from '@/components/ConfirmDialog.vue'
import { askConfirm } from '@/utils/confirm'
import ShiftsView from '@/views/ShiftsView.vue'
import { fetchEvent, fetchEventShifts, updateEvent, addEventShifts, cancelEvent, deleteEvent } from '@/api/events'
import { toShiftPayload, withDays, groupsProblem, usableGroups, blockProblem, blankGroup, daysBetween, dayKey, blockFromShifts, planChanges } from '@/utils/eventDays'
import { fetchShiftQualifications, updateShift, addShiftQualification, removeShiftQualification } from '@/api/shifts'
import { fetchQualifications } from '@/api/workers'

const route = useRoute()
const router = useRouter()
const eventId = route.params.id

const event = ref(null)
const shifts = ref([])
const loading = ref(true)
const loadError = ref('')
const actionError = ref('')
const busy = ref(false)

// Bumped to make the days table below load afresh (after days are added, visibility changes, ...).
const shiftsKey = ref(0)
const addingDays = ref(false)
const newDays = ref([]) // dates
const newGroups = ref([])
const qualifications = ref([])

// Modify: the whole event again — title, place, and every day with its groups.
const editing = ref(false)
const enabledTypes = ref(['on_site', 'meeting_point', 'online'])
const requireAddress = ref(true)
const editForm = ref({ title: '', description: '', ...blankPlace(), requires_contract: false, qualification_policy: 'strict', staffing_mode: 'open' })
const editBlock = ref(null)
let editStart = { qualification_policy: 'strict', staffing_mode: 'open' } // what the form showed when opened
const requirementRows = ref({}) // shift id -> [{ id, qualification_id }]
const editError = ref('')
const originalRange = ref({ from: '', to: '' }) // first and last day when Modify was opened

// An old error must not outlive the thing it was about.
watch(editBlock, () => { editError.value = '' }, { deep: true })
watch(newGroups, () => { if (addingDays.value) actionError.value = '' }, { deep: true })

// openDate: which day's hours to show first (clicking a day in the list above), '' = all days.
async function startEdit(openDate = '') {
  editError.value = ''
  addingDays.value = false
  await run(async () => {
    qualifications.value = await fetchQualifications()
    try {
      const settings = await fetchCompanySettings()
      if (settings.event_location_types?.length) enabledTypes.value = settings.event_location_types
      requireAddress.value = settings.event_requires_address !== false
    } catch {
      // Without the company's settings every kind of place is offered.
    }
    const live = shifts.value.filter((s) => s.status !== 'cancelled')
    const rows = await Promise.all(live.map((s) => fetchShiftQualifications(s.id).catch(() => [])))
    requirementRows.value = Object.fromEntries(live.map((s, i) => [s.id, rows[i]]))
    const ids = Object.fromEntries(live.map((s, i) => [s.id, rows[i].map((r) => r.qualification_id)]))

    editBlock.value = blockFromShifts(shifts.value, ids, event.value.title, event.value.description || '')
    const first = editBlock.value.days
    originalRange.value = { from: first[0] || '', to: first[first.length - 1] || '' }
    editForm.value = {
      title: event.value.title,
      description: event.value.description || '',
      ...placeFromEvent(event.value),
      requires_contract: Boolean(event.value.requires_contract),
      qualification_policy: live[0]?.qualification_policy || 'strict',
      staffing_mode: live[0]?.staffing_mode || 'open',
    }
    editStart = { qualification_policy: editForm.value.qualification_policy, staffing_mode: editForm.value.staffing_mode }
    if (typeof openDate === 'string' && editBlock.value.days.includes(openDate)) editBlock.value = { ...editBlock.value, open: openDate }
    editing.value = true
  })
}

// First or last day changed: days the new range adds get the shared hours, days it no
// longer covers drop out (they can be put back with ↺); days kept stay as they are.
function onRange(pattern) {
  if (pattern.length === 0) return
  const block = editBlock.value
  const [from, to] = [pattern[0], pattern[pattern.length - 1]]
  const old = originalRange.value
  const keep = block.days.filter((d) => d >= from && d <= to)
  const added = pattern.filter((d) => d < old.from || d > old.to)
  const days = [...new Set([...keep, ...added])].sort()
  const all = [...new Set([...block.all, ...pattern])].sort()
  editBlock.value = withDays({ ...block, all }, days)
}

function stopEdit() {
  editing.value = false
  editError.value = ''
}

async function saveEdit() {
  editError.value = ''
  const block = editBlock.value
  const title = editForm.value.title.trim()

  if (!title) {
    editError.value = 'The event needs a title.'
    return
  }
  if (block.days.length === 0) {
    editError.value = 'An event needs at least one day. To end it, use Cancel event.'
    return
  }
  const problem = blockProblem(block)
  if (problem) {
    editError.value = problem
    return
  }
  const placeIssue = placeProblem(editForm.value, { requireAddress: requireAddress.value })
  if (placeIssue) {
    editError.value = placeIssue
    return
  }

  const rateType = shifts.value[0]?.rate_type || 'hourly'
  const plan = planChanges(block, shifts.value, requirementRows.value, { eventTitle: title, rateType, eventDescription: editForm.value.description })
  const timeOrCancel = plan.updates.some((u) => u.payload.starts_at || u.payload.ends_at) || plan.cancels.length > 0

  if (event.value.workers_count > 0 && timeOrCancel) {
    const ok = await askConfirm({
      title: 'Save these changes?',
      message: `${plan.cancels.length} shift(s) will be cancelled and ${plan.updates.length} changed. Workers assigned to them will be emailed.`,
      confirmLabel: 'Yes, save',
      danger: false,
    })
    if (!ok) return
  }

  await run(async () => {
    const f = editForm.value
    const eventChanges = {}
    if (title !== event.value.title) eventChanges.title = title
    if (f.description !== (event.value.description || '')) eventChanges.description = f.description || null
    if (placeChanged(f, event.value)) Object.assign(eventChanges, placePayload(f))
    if (f.requires_contract !== Boolean(event.value.requires_contract)) eventChanges.requires_contract = f.requires_contract
    if (Object.keys(eventChanges).length) event.value = await updateEvent(eventId, eventChanges)

    // Policy and who fills it belong to every shift of the event.
    for (const s of shifts.value.filter((x) => x.status !== 'cancelled' && !plan.cancels.includes(x.id))) {
      const changes = {}
      // Only what was changed in this form: a day may have its own policy (set in the
      // list), and saving the form untouched must not flatten it.
      if (f.qualification_policy !== editStart.qualification_policy && s.qualification_policy !== f.qualification_policy) changes.qualification_policy = f.qualification_policy
      if (f.staffing_mode !== editStart.staffing_mode && s.staffing_mode !== f.staffing_mode) changes.staffing_mode = f.staffing_mode
      if (Object.keys(changes).length) await updateShift(s.id, changes)
    }

    for (const u of plan.updates) {
      if (Object.keys(u.payload).length) await updateShift(u.id, u.payload)
      for (const q of u.addQuals) await addShiftQualification(u.id, q)
      for (const r of u.removeQuals) await removeShiftQualification(u.id, r)
    }
    if (plan.creates.length) {
      await addEventShifts(eventId, {
        rate_type: rateType,
        qualification_policy: f.qualification_policy,
        staffing_mode: f.staffing_mode,
        shifts: plan.creates,
      })
    }
    for (const id of plan.cancels) await updateShift(id, { status: 'cancelled' })

    await load()
    shiftsKey.value += 1
    editing.value = false
  })
  if (actionError.value) {
    // Part of it may have been saved: show what is there now rather than a stale form.
    actionError.value = `${actionError.value} Some changes may already be saved — check the days below.`
    editing.value = false
    await load()
    shiftsKey.value += 1
  }
}

async function load() {
  loadError.value = ''
  try {
    const [e, s] = await Promise.all([fetchEvent(eventId), fetchEventShifts(eventId)])
    event.value = e
    shifts.value = s
  } catch (error) {
    loadError.value = error.response?.data?.message || 'Could not load this event.'
  } finally {
    loading.value = false
  }
}

onMounted(load)

// Clicking a day opens the event's edit form on that day.
async function openDayForEdit(date) {
  await startEdit(date)
  await nextTick()
  document.querySelector('.edit-form')?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}

// Places nobody has been assigned to yet.
const openSpots = computed(() => Math.max(0, (event.value?.needed_total ?? 0) - (event.value?.filled_total ?? 0)))
const isDraft = computed(() => event.value?.visibility === 'draft')
const isCancelled = computed(() => event.value && event.value.shifts_count > 0 && event.value.active_shifts_count === 0)

async function run(fn) {
  busy.value = true
  actionError.value = ''
  try {
    await fn()
  } catch (error) {
    actionError.value = error.response?.data?.message || 'That did not work. Please try again.'
  } finally {
    busy.value = false
  }
}

function setVisibility(visibility) {
  return run(async () => {
    event.value = await updateEvent(eventId, { visibility })
    shifts.value = await fetchEventShifts(eventId)
    shiftsKey.value += 1
  })
}

async function handleCancel() {
  const n = event.value.workers_count
  const warning = n > 0
    ? `Cancel "${event.value.title}"? All its shifts are cancelled and the ${n} assigned worker${n === 1 ? '' : 's'} will be emailed.`
    : `Cancel "${event.value.title}"? All its shifts are cancelled.`
  const ok = await askConfirm({ title: 'Cancel this event?', message: warning, confirmLabel: 'Yes, cancel the event' })
  if (!ok) return
  return run(async () => {
    event.value = await cancelEvent(eventId)
    shifts.value = await fetchEventShifts(eventId)
    shiftsKey.value += 1
  })
}

async function handleDelete() {
  const n = event.value.workers_count
  const workers = n > 0 ? ` The ${n} assigned worker${n === 1 ? '' : 's'} will be emailed that it is off.` : ''
  const ok = await askConfirm({
    title: 'Are you sure you want to delete this event?',
    message: `“${event.value.title}” and its ${event.value.shifts_count} shift${event.value.shifts_count === 1 ? '' : 's'} will be deleted for good.${workers} This can't be undone — to keep the history, cancel the event instead.`,
    confirmLabel: 'Yes, delete the event',
  })
  if (!ok) return
  return run(async () => {
    await deleteEvent(eventId)
    router.push({ name: 'events' })
  })
}

const hhmm = (iso) => {
  const d = new Date(iso)
  return `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`
}

/**
 * "Add days" starts from what the event already does: the groups (hours, people, pay,
 * requirements) of its first day, ready to be reused for the new days.
 */
async function toggleAddDays() {
  addingDays.value = !addingDays.value
  if (!addingDays.value || newGroups.value.length > 0) return

  const first = shifts.value.filter((s) => s.status !== 'cancelled')
  const firstDay = first[0] ? new Date(first[0].starts_at).toDateString() : null
  const sameDay = first.filter((s) => new Date(s.starts_at).toDateString() === firstDay)

  try {
    qualifications.value = await fetchQualifications()
    const required = await Promise.all(sameDay.map((s) => fetchShiftQualifications(s.id).catch(() => [])))

    newGroups.value = sameDay.length
      ? sameDay.map((s, i) => blankGroup({
          name: s.title.startsWith(event.value.title) ? s.title.slice(event.value.title.length).replace(/^\s*[–-]\s*/, '') : '',
          start: hhmm(s.starts_at),
          end: hhmm(s.ends_at),
          endEdited: true,
          endOffset: Math.max(0, daysBetween(dayKey(new Date(s.starts_at)), dayKey(new Date(s.ends_at)))),
          quantity: s.quantity_needed,
          rate: (s.rate_type === 'hourly' ? s.hourly_rate : s.fixed_amount) ?? '',
          qualification_ids: required[i].map((r) => r.qualification_id),
        }))
      : [blankGroup()]
  } catch {
    newGroups.value = [blankGroup()]
  }
}

function handleAddDays() {
  if (newDays.value.length === 0) {
    actionError.value = 'Pick the day(s) to add first.'
    return
  }
  const addProblem = groupsProblem(newGroups.value)
  if (addProblem) {
    actionError.value = addProblem
    return
  }
  return run(async () => {
    const rateType = shifts.value[0]?.rate_type || 'hourly'
    shifts.value = await addEventShifts(eventId, {
      rate_type: rateType,
      qualification_policy: shifts.value[0]?.qualification_policy,
      staffing_mode: shifts.value[0]?.staffing_mode,
      shifts: toShiftPayload(newDays.value, newGroups.value, { eventTitle: event.value.title, rateType }),
    })
    event.value = await fetchEvent(eventId)
    newDays.value = []
    addingDays.value = false
    shiftsKey.value += 1
  })
}

// The days table below changed something (an assignment, a status, ...): keep the counts up to date.
async function refreshCounts() {
  const [e, sh] = await Promise.all([fetchEvent(eventId), fetchEventShifts(eventId)])
  event.value = e
  shifts.value = sh
}
</script>

<template>
  <AppShell>
    <ConfirmDialog />
    <router-link :to="{ name: 'events' }" class="back-link">← All events</router-link>

    <p v-if="loading" class="loading-note">Loading…</p>
    <p v-else-if="loadError" class="form-error" role="alert">{{ loadError }}</p>

    <template v-else-if="event">
      <div class="page-header">
        <div>
          <h1 class="page-title">
            {{ event.title }}
            <span class="chip" :class="`chip--${event.visibility}`">
              {{ { draft: 'Draft', public: 'Public', private: 'Admin assign' }[event.visibility] }}
            </span>
            <span v-if="isCancelled" class="chip chip--cancelled">Cancelled</span>
          </h1>
          <p v-if="event.description" class="page-lead">{{ event.description }}</p>
          <p v-if="event.location_address" class="page-lead">📍 {{ event.location_address }}</p>
          <MapPreview v-if="event.location_address && event.location_type !== 'online'" :address="event.location_address" label="the address" class="header-map" />
          <p v-if="event.location_type === 'meeting_point' && event.meeting_address" class="page-lead">
            🤝 Everybody meets at {{ event.meeting_address }} —
            {{ event.meeting_time ? `at ${event.meeting_time}` : `${event.meeting_minutes_before} min before the start` }}
          </p>
          <MapPreview v-if="event.location_type === 'meeting_point'" :address="event.meeting_address" label="the meeting point" class="header-map" />
          <p v-if="event.location_type === 'online'" class="page-lead">
            💻 Online<template v-if="event.online_link"> — {{ event.online_link }}</template>
          </p>
          <p v-if="event.applicants_count > 0" class="applied-note">
            {{ event.applicants_count }} {{ event.applicants_count === 1 ? 'worker has' : 'workers have' }} applied — see “Applicants” on the days below.
          </p>
        </div>
      </div>

      <section v-if="!isCancelled" class="visibility-card">
        <template v-if="isDraft">
          <h2 class="card-title">Draft — nobody can see it yet</h2>
          <div class="card-actions">
            <button class="primary-button" :disabled="busy" @click="setVisibility('public')">Publish to everyone</button>
            <button class="secondary-button" :disabled="busy" @click="setVisibility('private')">Admin assign — I'll assign people</button>
          </div>
        </template>

        <template v-else-if="event.visibility === 'public'">
          <h2 class="card-title">Public — qualified workers can see and apply</h2>
          <div class="card-actions">
            <button class="secondary-button" :disabled="busy" @click="setVisibility('private')">Admin assign</button>
            <button v-if="event.workers_count === 0" class="secondary-button" :disabled="busy" @click="setVisibility('draft')">Back to draft</button>
            <button class="danger-button" :disabled="busy" @click="handleCancel">Cancel event</button>
          </div>
        </template>

        <template v-else>
          <h2 class="card-title">Admin assign — only the people you assign see it</h2>
          <p v-if="openSpots > 0" class="open-spots">
            {{ openSpots }} {{ openSpots === 1 ? 'spot is' : 'spots are' }} still empty. Open them and qualified workers can apply for them.
          </p>
          <p v-else-if="event.needed_total > 0" class="open-spots open-spots--full">Every spot is filled.</p>
          <div class="card-actions">
            <button v-if="openSpots > 0" class="primary-button" :disabled="busy" @click="setVisibility('public')">Open the empty spots to workers</button>
            <button v-if="event.workers_count === 0" class="secondary-button" :disabled="busy" @click="setVisibility('draft')">Back to draft</button>
            <button class="danger-button" :disabled="busy" @click="handleCancel">Cancel event</button>
          </div>
        </template>

        <p v-if="actionError" class="form-error" role="alert">{{ actionError }}</p>
      </section>

      <form v-if="editing" class="edit-form" @submit.prevent="saveEdit">
        <h2 class="section-title">Modify event</h2>
        <div class="edit-grid">
          <label class="field">
            <span class="field-label">Title</span>
            <input v-model="editForm.title" type="text" class="field-input" required />
          </label>
          <EventLocationFields v-model="editForm" class="field--wide" :enabled-types="enabledTypes" :require-address="requireAddress" />
          <label class="field">
            <span class="field-label">Qualification policy</span>
            <PolicyField v-model="editForm.qualification_policy" />
          </label>
          <label class="field">
            <span class="field-label">Who fills it</span>
            <select v-model="editForm.staffing_mode" class="field-input">
              <option value="open">Open — workers apply, you pick</option>
              <option value="assign">You assign — the worker confirms</option>
            </select>
          </label>
          <label class="check-line edit-wide">
            <input v-model="editForm.requires_contract" type="checkbox" />
            Workers sign a placement notice (Überlassungsmitteilung) when assigned
          </label>
          <label class="field edit-wide">
            <span class="field-label">Description <span class="label-hint">(for every day — a day can have its own: click the day below)</span></span>
            <textarea v-model="editForm.description" rows="10" class="field-input field-input--text"></textarea>
          </label>
        </div>

        <h2 class="section-title">Days and groups</h2>
        <EventDaysPicker
          :model-value="editBlock.days"
          :chips="false"
          :repeatable="false"
          :min-today="false"
          :initial-from="originalRange.from"
          :initial-to="originalRange.to"
          @pattern="onRange"
        />
        <div class="picker-gap"></div>
        <EventBlockEditor v-model="editBlock" :qualifications="qualifications" :rate-type="shifts[0]?.rate_type || 'hourly'" />

        <p v-if="editError" class="form-error" role="alert">{{ editError }}</p>
        <div class="card-actions">
          <button type="submit" class="primary-button" :disabled="busy">{{ busy ? 'Saving…' : 'Save changes' }}</button>
          <button type="button" class="secondary-button" :disabled="busy" @click="stopEdit">Cancel</button>
        </div>
        
      </form>

      <EventFilesPanel v-if="!editing" :event-id="eventId" :failed="Number(route.query.filesFailed) || 0" />

      <div v-if="!editing" class="days-head">
        <h2 class="section-title">Days ({{ event.active_shifts_count }})</h2>
        <div class="head-buttons">
          <button class="secondary-button" @click="router.push({ name: 'events', query: { duplicate: eventId } })">Duplicate event</button>
          <template v-if="!isCancelled">
            <button class="secondary-button" @click="startEdit()">Modify event</button>
            <button class="secondary-button" @click="toggleAddDays">{{ addingDays ? 'Close' : '+ Add days' }}</button>
          </template>
          <button class="danger-button" :disabled="busy" @click="handleDelete">Delete event</button>
        </div>
      </div>

      <div v-if="addingDays && !editing" class="add-days">
        <EventDaysPicker v-model="newDays" />
        <EventGroupsEditor v-model="newGroups" :qualifications="qualifications" :rate-type="shifts[0]?.rate_type || 'hourly'" :first-day="newDays[0] || ''" />
        <div class="card-actions">
          <button class="primary-button" :disabled="busy || newDays.length === 0" @click="handleAddDays">
            Add {{ newDays.length * usableGroups(newGroups).length || '' }} {{ newDays.length * usableGroups(newGroups).length === 1 ? 'shift' : 'shifts' }} to this event
          </button>
        </div>
      </div>

      <ShiftsView v-if="!editing" :key="shiftsKey" embedded :event-id="event.id" @changed="refreshCounts" @open-day="openDayForEdit" />
    </template>
  </AppShell>
</template>

<style scoped>
.back-link {
  display: inline-block;
  margin-bottom: 1rem;
  font-size: 0.85rem;
  font-weight: 600;
  color: var(--color-slate);
  text-decoration: none;
}

.page-header {
  margin-bottom: 1.25rem;
}

.page-title {
  font-family: var(--font-display);
  font-weight: 700;
  margin: 0 0 0.35rem;
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.6rem;
}

.page-lead {
  color: var(--color-slate);
  margin: 0.2rem 0 0;
  max-width: 64ch;
  font-size: 0.9rem;
}

.chip {
  display: inline-block;
  font-family: var(--font-body, inherit);
  font-size: 0.74rem;
  font-weight: 600;
  padding: 0.15rem 0.6rem;
  border-radius: 999px;
  background: rgba(74, 90, 106, 0.12);
  color: var(--color-slate);
}

.chip.chip--public,
.chip.chip--status-open {
  background: rgba(76, 139, 108, 0.15);
  color: var(--color-green);
}

.chip.chip--private,
.chip.chip--status-awaiting_confirmation {
  background: rgba(212, 148, 58, 0.18);
  color: var(--color-amber-dark);
}

.chip.chip--cancelled,
.chip.chip--status-cancelled {
  background: rgba(181, 83, 63, 0.12);
  color: var(--color-danger);
}

.visibility-card {
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 10px;
  padding: 1.25rem 1.5rem;
  margin-bottom: 1.75rem;
  max-width: 900px;
}

.card-title {
  font-size: 1rem;
  margin: 0 0 0.4rem;
}


.card-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.6rem;
  margin: 0.75rem 0;
}

.card-hint {
  margin: 0.5rem 0 0;
  font-size: 0.82rem;
  color: var(--color-slate);
  max-width: 70ch;
}

.primary-button,
.secondary-button,
.danger-button {
  padding: 0.5rem 1rem;
  font: inherit;
  font-size: 0.85rem;
  font-weight: 600;
  border-radius: 8px;
  cursor: pointer;
}

.primary-button {
  color: var(--color-ink);
  background: var(--color-amber);
  border: 1px solid var(--color-amber);
}

.secondary-button {
  color: var(--color-ink);
  background: #fff;
  border: 1px solid var(--color-ink);
}

.danger-button {
  color: var(--color-danger);
  background: #fff;
  border: 1px solid var(--color-danger);
}

button:disabled {
  opacity: 0.55;
  cursor: default;
}

.days-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 1rem;
  margin-bottom: 0.75rem;
}

.section-title {
  font-size: 1.05rem;
  margin: 0;
}

.add-days {
  display: flex;
  flex-direction: column;
  gap: 1.25rem;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 10px;
  padding: 1.25rem 1.5rem;
  margin-bottom: 1rem;
  max-width: 900px;
}

.shifts-table {
  width: 100%;
  border-collapse: collapse;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 10px;
  overflow: hidden;
  font-size: 0.88rem;
}

.shifts-table th {
  text-align: left;
  font-size: 0.74rem;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: var(--color-slate);
  padding: 0.7rem 1rem;
  border-bottom: 1px solid var(--color-line);
}

.shifts-table td {
  padding: 0.75rem 1rem;
  border-bottom: 1px solid var(--color-line);
  vertical-align: top;
}

.sub {
  display: block;
  font-size: 0.78rem;
  color: var(--color-slate);
}

.actions-cell {
  white-space: nowrap;
  text-align: right;
}

.text-action {
  margin-left: 0.9rem;
  background: none;
  border: none;
  padding: 0;
  font: inherit;
  font-size: 0.82rem;
  font-weight: 600;
  color: var(--color-amber-dark);
  text-decoration: none;
  cursor: pointer;
}

.form-error {
  color: var(--color-danger);
  font-size: 0.85rem;
  margin: 0.5rem 0 0;
}

.loading-note {
  color: var(--color-slate);
}
.day-summary {
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
  margin-bottom: 1rem;
}

.day-line {
  display: flex;
  align-items: center;
  gap: 1rem;
  padding: 0.55rem 0.9rem;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  background: #fff;
  font: inherit;
  font-size: 0.88rem;
  text-align: left;
  cursor: pointer;
}

.day-line.day-line--open {
  outline: 2px solid var(--color-ink);
  outline-offset: 1px;
}

.day-line-date {
  min-width: 11rem;
  font-weight: 700;
}

.day-line-fill {
  color: var(--color-slate);
}

.day-line-fill.day-line-fill--full {
  color: var(--color-green);
  font-weight: 700;
}

.day-line-open {
  margin-left: auto;
  font-size: 0.8rem;
  font-weight: 700;
  color: var(--color-amber-dark);
}

.day-line-applied {
  padding: 0.1rem 0.5rem;
  border-radius: 999px;
  background: #fdebc8;
  color: #8a5a00;
  font-size: 0.74rem;
  font-weight: 700;
}

.link-all {
  align-self: flex-start;
  border: 0;
  background: none;
  font: inherit;
  font-size: 0.82rem;
  font-weight: 600;
  color: var(--color-slate);
  text-decoration: underline;
  cursor: pointer;
}

.open-spots {
  margin: 0 0 0.9rem;
  padding: 0.5rem 0.8rem;
  border-radius: 8px;
  background: #fdebc8;
  color: #8a5a00;
  font-size: 0.88rem;
  font-weight: 600;
}

.open-spots.open-spots--full {
  background: rgba(76, 139, 108, 0.15);
  color: var(--color-green);
}

.applied-note {
  display: inline-block;
  margin: 0.4rem 0 0;
  padding: 0.3rem 0.7rem;
  border-radius: 8px;
  background: #fdebc8;
  color: #8a5a00;
  font-size: 0.85rem;
  font-weight: 700;
}

.edit-form {
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 10px;
  padding: 1.25rem 1.5rem;
  margin-bottom: 1.5rem;
}

.field {
  display: block;
}

.field-label {
  display: block;
  font-size: 0.78rem;
  font-weight: 600;
  color: var(--color-slate);
  margin-bottom: 0.35rem;
}

.field-input {
  width: 100%;
  box-sizing: border-box;
  padding: 0.5rem 0.65rem;
  border: 1px solid var(--color-line);
  border-radius: 6px;
  font: inherit;
  font-size: 0.9rem;
  background: #fff;
}

.check-line {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  font-size: 0.9rem;
}

.label-hint {
  font-weight: 400;
}

.picker-gap {
  height: 0.9rem;
}

.field--wide {
  grid-column: 1 / -1;
}

.header-map {
  margin: 0.2rem 0 0.8rem;
  max-width: 40rem;
}

.edit-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
  gap: 1rem;
}

.field-input--text {
  min-height: 14rem;
  line-height: 1.5;
  resize: vertical;
}

.edit-wide {
  grid-column: 1 / -1;
}

.edit-hint {
  margin: 0.7rem 0 0;
  font-size: 0.8rem;
  color: var(--color-slate);
}

.head-buttons {
  display: flex;
  gap: 0.5rem;
  flex-wrap: wrap;
}
</style>
