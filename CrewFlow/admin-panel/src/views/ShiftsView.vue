<script setup>
import { ref, computed, watch, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import AppShell from '@/components/layout/AppShell.vue'
import ShiftCandidatesPanel from '@/components/ShiftCandidatesPanel.vue'
import ConfirmDialog from '@/components/ConfirmDialog.vue'
import PolicyField from '@/components/PolicyField.vue'
import EventTeamsPanel from '@/components/EventTeamsPanel.vue'
import { fetchTeams } from '@/api/teams'
import { askConfirm } from '@/utils/confirm'
import {
  fetchShifts,
  createShift,
  updateShift,
  deleteShift,
  fetchShiftInterests,
  fetchShiftAssignments,
  createAssignment,
  deleteAssignment,
  fetchShiftQualifications,
  addShiftQualification,
  removeShiftQualification,
} from '@/api/shifts'
import { fetchBranches, fetchQualifications } from '@/api/workers'

// Also used inside an event's page (embedded): just the table with every option, for the
// days of that one event — no page frame or header.
const props = defineProps({
  embedded: { type: Boolean, default: false },
  eventId: { type: Number, default: null },
  // Only the shifts starting on this day ('YYYY-MM-DD'), on an event's page.
  day: { type: String, default: '' },
})
const emit = defineEmits(['changed', 'open-day'])

const route = useRoute()
const router = useRouter()

const shifts = ref([])
// ?event=<id> — arrived from an event's page: show only that event's days.
const eventFilter = computed(() => props.eventId ?? (route.query.event ? Number(route.query.event) : null))
// The event page keeps its own counts (people assigned, ...) — tell it when the shifts changed.
watch(shifts, () => {
  emit('changed')
  if (props.embedded) {
    teamsTick.value += 1
    loadTeams()
  }
})

// Teams, inside each day of an event's page: one line per day under its last row,
// opening into that day's teams (split, move people, lead, note, chat).
const teamDays = ref([])
const teamsOpen = ref(null) // the day ('YYYY-MM-DD') whose teams are open
const teamsTick = ref(0) // bumped when assignments change, so an open day shows fresh people

async function loadTeams() {
  if (!props.embedded || !props.eventId) return
  try {
    teamDays.value = (await fetchTeams(props.eventId)).days
  } catch {
    teamDays.value = [] // no right to see teams, or none yet: no teams line
  }
}

/** [info] under the last row of a day that has people or teams, else []. */
function teamRow(shift, idx) {
  if (!props.embedded) return []
  const next = visibleShifts.value[idx + 1]
  const date = localDay(shift.starts_at)
  if (next && localDay(next.starts_at) === date) return []
  // Every day gets the line — even one nobody is assigned to yet (teams can be prepared in advance).
  const day = teamDays.value.find((d) => d.date === date) || { workers: [], teams: [] }
  return [{ date, workers: day.workers.length, teams: day.teams, unassigned: day.workers.filter((w) => !w.team_id).length }]
}

const localDay = (iso) => {
  const d = new Date(iso)
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}
const visibleShifts = computed(() => {
  const ofEvent = eventFilter.value ? shifts.value.filter((s) => s.event_id === eventFilter.value) : shifts.value
  const ofDay = props.day ? ofEvent.filter((s) => localDay(s.starts_at) === props.day) : ofEvent
  // On an event's page the days read from the first to the last.
  return props.embedded ? [...ofDay].sort((a, b) => new Date(a.starts_at) - new Date(b.starts_at) || a.id - b.id) : ofDay
})
const filterTitle = computed(() => shifts.value.find((s) => s.event_id === eventFilter.value)?.event?.title || 'this event')
function clearEventFilter() {
  router.replace({ name: 'shifts' })
}
const branches = ref([])
const qualifications = ref([]) // the company's catalog — what a shift can require
const notice = ref('')
const loading = ref(true)
const loadError = ref('')

const showForm = ref(false)
const creating = ref(false)
const createError = ref('')

// "Modify" — inline edit, one row expands below the shift being edited.
const editingId = ref(null)
const editForm = ref({})
const saving = ref(false)
const editError = ref('')

// "Applicants" — a separate inline panel, who's expressed interest and
// who's already assigned, with an "Assign" action per pending interest.
const viewingApplicantsId = ref(null)
const shiftInterests = ref([])
const STATUS_NAMES = {
  open: 'Open — nobody assigned',
  awaiting_confirmation: 'Awaiting confirmation',
  partially_filled: 'Partly confirmed',
  filled: 'Filled',
}
const statusLabel = (status) => STATUS_NAMES[status] || String(status).replace(/_/g, ' ')
const shiftAssignments = ref([])
// Removed (cancelled) assignments stay in the API for history; the list shows only live ones.
const activeAssignments = computed(() =>
  shiftAssignments.value.filter((a) => a.status !== 'cancelled'),
)
const loadingApplicants = ref(false)
const assigningKey = ref(null)
const assignError = ref('')
const assignErrorWorker = ref(null) // who the error is about: { id, name } — to link to their profile

// "Find workers" — the candidates panel (qualified + available, best first).
const findingWorkersId = ref(null)

const form = ref({
  title: '',
  description: '',
  branch_id: '',
  location_address: '',
  quantity_needed: 1,
  rate_type: 'hourly',
  hourly_rate: '',
  fixed_amount: '',
  starts_at: '',
  ends_at: '',
  qualification_policy: 'strict',
  staffing_mode: 'open',
  qualification_ids: [], // required qualifications — saved right after the shift itself
})

// The end copies the start (date and time) until it has been typed by hand — usually only
// the hour needs changing.
const endEdited = ref(false)
watch(
  () => form.value.starts_at,
  (value) => {
    if (value && !endEdited.value) form.value.ends_at = value
  },
)

async function loadAll() {
  loading.value = true
  loadError.value = ''
  try {
    const [s, b, q] = await Promise.all([fetchShifts(), fetchBranches(), fetchQualifications()])
    shifts.value = s
    branches.value = b
    qualifications.value = q
    if (b.length > 0 && !form.value.branch_id) form.value.branch_id = b[0].id
  } catch (error) {
    loadError.value = error.response?.data?.message || 'Could not load shifts. Check your connection and try again.'
  } finally {
    loading.value = false
  }
}

onMounted(loadAll)

function resetForm() {
  endEdited.value = false
  form.value = {
    title: '',
    description: '',
    branch_id: branches.value[0]?.id || '',
    location_address: '',
    quantity_needed: 1,
    rate_type: 'hourly',
    hourly_rate: '',
    fixed_amount: '',
    starts_at: '',
    ends_at: '',
    qualification_policy: 'strict',
    staffing_mode: 'open',
    qualification_ids: [],
  }
}

async function handleCreate() {
  creating.value = true
  createError.value = ''
  notice.value = ''
  try {
    const { qualification_ids: requiredIds, ...payload } = form.value
    if (payload.rate_type === 'hourly') delete payload.fixed_amount
    else delete payload.hourly_rate

    const created = await createShift(payload)

    // The requirements are separate records, so they're saved after the shift
    // itself. If one fails the shift still exists — say so, rather than
    // pretending nothing was created.
    const saved = await Promise.allSettled(requiredIds.map((id) => addShiftQualification(created.id, id)))
    if (saved.some((r) => r.status === 'rejected')) {
      notice.value = 'The shift was created, but some required qualifications could not be saved — open Modify to add them again.'
    }

    shifts.value = [created, ...shifts.value]
    showForm.value = false
    resetForm()

    // A shift the dispatcher fills by hand needs people right away.
    if (created.staffing_mode === 'assign') openFindWorkers(created)
  } catch (error) {
    const fieldErrors = error.response?.data?.errors
    createError.value = fieldErrors
      ? Object.values(fieldErrors).flat().join(' ')
      : error.response?.data?.message || 'Could not create this shift. Please check the details and try again.'
  } finally {
    creating.value = false
  }
}

function formatDateRange(shift) {
  if (!shift.starts_at) return ''
  const start = new Date(shift.starts_at)
  const end = shift.ends_at ? new Date(shift.ends_at) : null
  const dateFmt = { month: 'short', day: 'numeric', year: 'numeric' }
  const timeFmt = { hour: '2-digit', minute: '2-digit' }
  const datePart = start.toLocaleDateString(undefined, dateFmt)
  const startTime = start.toLocaleTimeString(undefined, timeFmt)
  const endTime = end ? end.toLocaleTimeString(undefined, timeFmt) : ''
  return endTime ? `${datePart}, ${startTime} – ${endTime}` : `${datePart}, ${startTime}`
}

function rateLabel(shift) {
  if (shift.rate_type === 'hourly' && shift.hourly_rate) return `€${shift.hourly_rate}/hr`
  if (shift.rate_type === 'fixed' && shift.fixed_amount) return `€${shift.fixed_amount} fixed`
  return '—'
}

// datetime-local inputs need "YYYY-MM-DDTHH:mm" — the API returns a
// full ISO timestamp, so this trims it down to what the input expects.
function toLocalInput(isoString) {
  if (!isoString) return ''
  const d = new Date(isoString)
  const pad = (n) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
}

// What the shift required when Modify opened — so saving can tell what was added or removed.
const editRequirements = ref([])

async function startEdit(shift) {
  editingId.value = shift.id
  viewingApplicantsId.value = null
  findingWorkersId.value = null
  editError.value = ''
  editRequirements.value = []
  editForm.value = {
    title: shift.title,
    description: shift.description || '',
    branch_id: shift.branch_id,
    location_address: shift.location_address || '',
    quantity_needed: shift.quantity_needed,
    rate_type: shift.rate_type,
    hourly_rate: shift.hourly_rate || '',
    fixed_amount: shift.fixed_amount || '',
    starts_at: toLocalInput(shift.starts_at),
    ends_at: toLocalInput(shift.ends_at),
    qualification_policy: shift.qualification_policy,
    staffing_mode: shift.staffing_mode || 'open',
    qualification_ids: [],
  }

  try {
    const required = await fetchShiftQualifications(shift.id)
    // Only for the row still being edited — the user may have moved on while this loaded.
    if (editingId.value === shift.id) {
      editRequirements.value = required
      editForm.value.qualification_ids = required.filter((r) => !r.shift_position_id).map((r) => r.qualification_id)
    }
  } catch {
    editError.value = 'Could not load this shift\'s required qualifications.'
  }
}

function cancelEdit() {
  editingId.value = null
}

async function saveEdit(shift) {
  saving.value = true
  editError.value = ''
  try {
    const { qualification_ids: wantedIds, ...payload } = editForm.value
    if (payload.rate_type === 'hourly') delete payload.fixed_amount
    else delete payload.hourly_rate

    const updated = await updateShift(shift.id, payload)

    // Shift-wide requirements only (position-level ones are managed elsewhere).
    const current = editRequirements.value.filter((r) => !r.shift_position_id)
    const toRemove = current.filter((r) => !wantedIds.includes(r.qualification_id))
    const toAdd = wantedIds.filter((id) => !current.some((r) => r.qualification_id === id))
    await Promise.all([
      ...toRemove.map((r) => removeShiftQualification(shift.id, r.id)),
      ...toAdd.map((id) => addShiftQualification(shift.id, id)),
    ])

    shifts.value = shifts.value.map((s) => (s.id === shift.id ? updated : s))
    editingId.value = null
  } catch (error) {
    const fieldErrors = error.response?.data?.errors
    editError.value = fieldErrors
      ? Object.values(fieldErrors).flat().join(' ')
      : error.response?.data?.message || 'Could not save these changes. Please try again.'
  } finally {
    saving.value = false
  }
}

/**
 * "Disable" just sets status to cancelled (or back to open) through the
 * same update endpoint — keeps the shift and its full interest/
 * assignment history intact. A cancelled shift stops showing up in a
 * worker's "Available shifts" (see ShiftController::index()), but stays
 * visible here for the admin either way.
 */
async function toggleStatus(shift) {
  const newStatus = shift.status === 'cancelled' ? 'open' : 'cancelled'
  const updated = await updateShift(shift.id, { status: newStatus })
  shifts.value = shifts.value.map((s) => (s.id === shift.id ? updated : s))
}

// Policy dropdown in the table: saves straight away, no Modify needed.
const policyError = ref('')
async function changePolicy(shift, value) {
  policyError.value = ''
  try {
    const updated = await updateShift(shift.id, { qualification_policy: value })
    shifts.value = shifts.value.map((s) => (s.id === shift.id ? updated : s))
  } catch (error) {
    // Put the dropdown back to what is really saved.
    shifts.value = shifts.value.map((s) => (s.id === shift.id ? { ...s } : s))
    policyError.value = error.response?.data?.message || 'Could not change the policy.'
  }
}

/**
 * A real, permanent delete — unlike Disable, which just cancels while
 * keeping history. This also deletes every interest/assignment tied to
 * the shift (the backend cascades). Confirmed since it can't be undone.
 */
async function handleDelete(shift) {
  const warning = `Delete "${shift.title}" permanently? This also deletes every worker's interest/assignment tied to it. This can't be undone — consider Disable instead if you just want to stop it from being taken.`
  const ok = await askConfirm({ title: 'Are you sure you want to delete this shift?', message: warning, confirmLabel: 'Yes, delete the shift' })
  if (!ok) return

  await deleteShift(shift.id)
  shifts.value = shifts.value.filter((s) => s.id !== shift.id)
  if (editingId.value === shift.id) editingId.value = null
}

async function toggleApplicants(shift) {
  if (viewingApplicantsId.value === shift.id) {
    viewingApplicantsId.value = null
    return
  }

  viewingApplicantsId.value = shift.id
  editingId.value = null
  findingWorkersId.value = null
  assignError.value = ''
  loadingApplicants.value = true
  try {
    const [interests, assignments] = await Promise.all([
      fetchShiftInterests(shift.id),
      fetchShiftAssignments(shift.id),
    ])
    shiftInterests.value = interests
    shiftAssignments.value = assignments
  } finally {
    loadingApplicants.value = false
  }
}

function openFindWorkers(shift) {
  findingWorkersId.value = shift.id
  viewingApplicantsId.value = null
  editingId.value = null
}

function toggleFindWorkers(shift) {
  if (findingWorkersId.value === shift.id) findingWorkersId.value = null
  else openFindWorkers(shift)
}

// An assignment made from the panel changes the shift's filled count and status.
async function refreshShifts() {
  shifts.value = await fetchShifts()
}

/**
 * Turns a pending interest into a real assignment — the backend marks
 * the interest itself "converted" automatically, so after this call it
 * moves out of the interests list into the assignments list on its own.
 */
async function handleAssign(shift, interest) {
  const key = interest.id
  assigningKey.value = key
  assignError.value = ''
  assignErrorWorker.value = null
  try {
    await createAssignment(shift.id, {
      worker_id: interest.worker_id,
      shift_position_id: interest.shift_position_id,
    })
    const [interests, assignments] = await Promise.all([
      fetchShiftInterests(shift.id),
      fetchShiftAssignments(shift.id),
    ])
    shiftInterests.value = interests
    shiftAssignments.value = assignments
    // The list a shift's confirmed_count/status comes from just changed.
    shifts.value = await fetchShifts()
  } catch (error) {
    assignError.value = error.response?.data?.message || 'Could not assign this worker.'
    assignErrorWorker.value = { id: interest.worker_id, name: interest.worker_name }
  } finally {
    assigningKey.value = null
  }
}

/**
 * Removing an assignment directly — no approval step needed, this is
 * the dispatcher's own action. Confirmed since the worker loses their
 * spot immediately.
 */
async function handleRemoveAssignment(shift, assignment) {
  const ok = await askConfirm({
    title: 'Remove this worker?',
    message: `${assignment.worker_name} loses their spot on this shift right away.`,
    confirmLabel: 'Yes, remove',
  })
  if (!ok) return

  assigningKey.value = `remove-${assignment.id}`
  assignError.value = ''
  try {
    await deleteAssignment(assignment.id)
    const [interests, assignments] = await Promise.all([
      fetchShiftInterests(shift.id),
      fetchShiftAssignments(shift.id),
    ])
    shiftInterests.value = interests
    shiftAssignments.value = assignments
    shifts.value = await fetchShifts()
  } catch (error) {
    assignError.value = error.response?.data?.message || 'Could not remove this assignment.'
  } finally {
    assigningKey.value = null
  }
}
</script>

<template>
  <component :is="embedded ? 'div' : AppShell">
    <ConfirmDialog v-if="!embedded" />
    <div v-if="!embedded" class="page-header">
      <div>
        <h1 class="page-title">Shifts</h1>
        <p class="page-lead">New work is created from <router-link to="/events">Events</router-link>.</p>
      </div>
    </div>

    <p v-if="notice" class="form-error" role="status">{{ notice }}</p>

    <p v-if="eventFilter && !embedded" class="event-filter">
      Showing the days of <strong>{{ filterTitle }}</strong>
      · <router-link :to="{ name: 'event', params: { id: eventFilter } }">Back to the event</router-link>
      · <button class="filter-clear" @click="clearEventFilter">Show all shifts</button>
    </p>

    <p v-if="policyError" class="form-error" role="alert">{{ policyError }}</p>
    <p v-if="loading" class="loading-note">Loading…</p>
    <p v-else-if="loadError" class="form-error" role="alert">{{ loadError }}</p>

    <table v-else-if="shifts.length > 0" class="shifts-table">
      <thead>
        <tr>
          <th>Title</th>
          <th>When</th>
          <th>Filled</th>
          <th>Rate</th>
          <th>Status</th>
          <th>Policy</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        <template v-for="(shift, idx) in visibleShifts" :key="shift.id">
          <tr>
            <td>
              <button v-if="embedded" type="button" class="row-link" title="Open this day" @click="emit('open-day', localDay(shift.starts_at))">{{ shift.title }}</button>
              <template v-else>{{ shift.title }}</template>
              <router-link
                v-if="shift.event && !embedded"
                :to="{ name: 'event', params: { id: shift.event.id } }"
                class="mode-tag mode-tag--event"
                :title="`Part of the event “${shift.event.title}” (${shift.event.visibility})`"
              >
                Event · {{ shift.event.visibility }}
              </router-link>
              <span v-if="shift.staffing_mode === 'assign'" class="mode-tag" title="Workers can't see or apply for this — you assign them">You assign</span>
            </td>
            <td>
              <button v-if="embedded" type="button" class="row-link" title="Open this day" @click="emit('open-day', localDay(shift.starts_at))">{{ formatDateRange(shift) }}</button>
              <template v-else>{{ formatDateRange(shift) }}</template>
            </td>
            <td>
              {{ shift.confirmed_count }}/{{ shift.quantity_needed }}
              <span v-if="shift.applicants_count > 0" class="applied-chip">{{ shift.applicants_count }} applied</span>
              <span v-if="shift.awaiting_count > 0" class="confirmed-names">{{ shift.awaiting_count }} awaiting confirmation</span>
              <span v-if="shift.confirmed_workers?.length > 0" class="confirmed-names">
                {{ shift.confirmed_workers.map((w) => w.name).join(', ') }}
              </span>
            </td>
            <td>{{ rateLabel(shift) }}</td>
            <td><span class="status-chip" :class="`status-chip--${shift.status}`">{{ statusLabel(shift.status) }}</span></td>
            <td>
              <PolicyField compact :model-value="shift.qualification_policy" @change="changePolicy(shift, $event)" />
            </td>
            <td class="actions-cell">
              <button class="text-action" @click="toggleFindWorkers(shift)">
                {{ findingWorkersId === shift.id ? 'Hide workers' : 'Find workers' }}
              </button>
              <button class="text-action" @click="toggleApplicants(shift)">
                {{ viewingApplicantsId === shift.id ? 'Hide applicants' : shift.applicants_count > 0 ? `Applicants (${shift.applicants_count})` : 'Applicants' }}
              </button>
              <button class="text-action" @click="editingId === shift.id ? cancelEdit() : startEdit(shift)">
                {{ editingId === shift.id ? 'Cancel' : 'Modify' }}
              </button>
              <button class="text-action" @click="toggleStatus(shift)">
                {{ shift.status === 'cancelled' ? 'Enable' : 'Disable' }}
              </button>
              <button class="text-action text-action--danger" @click="handleDelete(shift)">Delete</button>
            </td>
          </tr>
          <tr v-if="findingWorkersId === shift.id">
            <td colspan="7">
              <ShiftCandidatesPanel :shift="shift" @changed="refreshShifts" />
            </td>
          </tr>
          <tr v-if="viewingApplicantsId === shift.id">
            <td colspan="7">
              <div class="applicants-panel">
                <p v-if="loadingApplicants" class="loading-note">Loading…</p>
                <template v-else>
                  <h4 class="applicants-heading">Interested (not yet assigned)</h4>
                  <div v-if="shiftInterests.length > 0" class="applicant-list">
                    <div v-for="interest in shiftInterests" :key="interest.id" class="applicant-row">
                      <div>
                        <router-link :to="{ name: 'workers-detail', params: { userId: interest.worker_id } }" target="_blank" class="applicant-name applicant-link" title="Open this worker's profile">{{ interest.worker_name }}</router-link>
                        <span v-if="interest.role_name" class="applicant-role">{{ interest.role_name }}</span>
                        <span class="applicant-status" :class="`applicant-status--${interest.status}`">{{ interest.status }}</span>
                        <span v-if="interest.qualification_warning" class="applicant-warning">doesn't fully meet requirements</span>
                      </div>
                      <button
                        class="assign-button"
                        :disabled="assigningKey === interest.id"
                        @click="handleAssign(shift, interest)"
                      >
                        {{ assigningKey === interest.id ? 'Assigning…' : 'Assign' }}
                      </button>
                    </div>
                  </div>
                  <p v-else class="empty-note">No one has expressed interest yet.</p>

                  <p v-if="assignError" class="form-error" role="alert">
                    {{ assignError }}
                    <router-link
                      v-if="assignErrorWorker"
                      :to="{ name: 'workers-detail', params: { userId: assignErrorWorker.id } }"
                      target="_blank"
                      class="error-link"
                    >
                      Check {{ assignErrorWorker.name }}'s profile ↗
                    </router-link>
                  </p>

                  <h4 class="applicants-heading applicants-heading--spaced">Assigned</h4>
                  <div v-if="activeAssignments.length > 0" class="applicant-list">
                    <div v-for="assignment in activeAssignments" :key="assignment.id" class="applicant-row">
                      <div>
                        <router-link :to="{ name: 'workers-detail', params: { userId: assignment.worker_id } }" target="_blank" class="applicant-name applicant-link" title="Open this worker's profile">{{ assignment.worker_name }}</router-link>
                        <span v-if="assignment.role_name" class="applicant-role">{{ assignment.role_name }}</span>
                        <span
                          class="applicant-status"
                          :class="assignment.status === 'confirmed' ? 'applicant-status--confirmed' : 'applicant-status--pending'"
                        >
                          {{ assignment.status === 'confirmed' ? 'Confirmed' : 'Awaiting worker confirmation' }}
                        </span>
                      </div>
                      <button
                        class="remove-button"
                        :disabled="assigningKey === `remove-${assignment.id}`"
                        @click="handleRemoveAssignment(shift, assignment)"
                      >
                        {{ assigningKey === `remove-${assignment.id}` ? 'Removing…' : 'Remove' }}
                      </button>
                    </div>
                  </div>
                  <p v-else class="empty-note">No one assigned yet.</p>
                </template>
              </div>
            </td>
          </tr>
          <tr v-if="editingId === shift.id">
            <td colspan="7">
              <div class="edit-form">
                <div class="field-grid edit-grid">
                  <label class="field span-6">
                    <span class="field-label">Title</span>
                    <input v-model="editForm.title" type="text" class="field-input" required />
                  </label>
                  <label class="field span-4">
                    <span class="field-label">Branch</span>
                    <select v-model="editForm.branch_id" class="field-input" required>
                      <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                    </select>
                  </label>
                  <label class="field span-2">
                    <span class="field-label">People needed</span>
                    <input v-model.number="editForm.quantity_needed" type="number" min="1" class="field-input" />
                  </label>
                  <label class="field span-3">
                    <span class="field-label">Starts</span>
                    <input v-model="editForm.starts_at" type="datetime-local" class="field-input" />
                  </label>
                  <label class="field span-3">
                    <span class="field-label">Ends</span>
                    <input v-model="editForm.ends_at" type="datetime-local" class="field-input" />
                  </label>
                  <label class="field span-3">
                    <span class="field-label">Rate type</span>
                    <select v-model="editForm.rate_type" class="field-input">
                      <option value="hourly">Hourly</option>
                      <option value="fixed">Fixed</option>
                    </select>
                  </label>
                  <label v-if="editForm.rate_type === 'hourly'" class="field span-3">
                    <span class="field-label">Hourly rate (€)</span>
                    <input v-model="editForm.hourly_rate" type="number" min="0" step="0.01" class="field-input" />
                  </label>
                  <label v-else class="field span-3">
                    <span class="field-label">Fixed amount (€)</span>
                    <input v-model="editForm.fixed_amount" type="number" min="0" step="0.01" class="field-input" />
                  </label>
                  <label class="field span-6">
                    <span class="field-label">Qualification policy</span>
                    <PolicyField v-model="editForm.qualification_policy" />
                  </label>
                  <label class="field span-6">
                    <span class="field-label">Who fills it</span>
                    <select v-model="editForm.staffing_mode" class="field-input">
                      <option value="open">Open — workers apply, you pick</option>
                      <option value="assign">You assign — the worker confirms</option>
                    </select>
                  </label>
                  <fieldset v-if="qualifications.length" class="field field--wide requirements">
                    <legend class="field-label">Required qualifications <span class="field-hint">(none = anyone)</span></legend>
                    <label v-for="q in qualifications" :key="q.id" class="requirement-option">
                      <input v-model="editForm.qualification_ids" type="checkbox" :value="q.id" />
                      {{ q.name }}
                    </label>
                  </fieldset>
                  <label class="field field--wide">
                    <span class="field-label">Location address</span>
                    <input v-model="editForm.location_address" type="text" class="field-input" />
                  </label>
                  <label class="field field--wide">
                    <span class="field-label">Description</span>
                    <textarea v-model="editForm.description" class="field-input field-input--text" rows="10"></textarea>
                  </label>
                </div>
                <p v-if="editError" class="form-error" role="alert">{{ editError }}</p>
                <button class="create-button" :disabled="saving" @click="saveEdit(shift)">
                  {{ saving ? 'Saving…' : 'Save changes' }}
                </button>
              </div>
            </td>
          </tr>
          <tr v-for="t in teamRow(shift, idx)" :key="`teams-${t.date}`" class="teams-row">
            <td colspan="7">
              <button type="button" class="teams-toggle" :aria-expanded="teamsOpen === t.date" @click="teamsOpen = teamsOpen === t.date ? null : t.date">
                <span aria-hidden="true">👥</span>
                <template v-if="t.teams.length">
                  <strong>Teams</strong>
                  <span v-for="tm in t.teams" :key="tm.id" class="team-pill">{{ tm.name }} {{ tm.members.length }}<template v-if="tm.capacity">/{{ tm.capacity }}</template></span>
                  <span v-if="t.unassigned" class="team-pill team-pill--warn">{{ t.unassigned }} not in a team</span>
                </template>
                <template v-else>
                  <strong>Make teams</strong>
                  <span class="teams-hint">{{ t.workers ? `${t.workers} ${t.workers === 1 ? 'person' : 'people'} assigned — cars, crews, stations` : 'nobody assigned yet — you can prepare teams now' }}</span>
                </template>
                <span class="teams-chevron" aria-hidden="true">{{ teamsOpen === t.date ? '▾' : '▸' }}</span>
              </button>
              <EventTeamsPanel v-if="teamsOpen === t.date" :key="`${t.date}-${teamsTick}`" :event-id="eventFilter" :date="t.date" @changed="loadTeams" />
            </td>
          </tr>
        </template>
      </tbody>
    </table>
    <p v-else class="empty-note">No shifts yet — create an event first.</p>
  </component>
</template>

<style scoped>
.event-filter {
  margin: 0 0 1rem;
  font-size: 0.88rem;
  color: var(--color-slate);
}

.filter-clear {
  background: none;
  border: none;
  padding: 0;
  font: inherit;
  font-weight: 600;
  color: var(--color-amber-dark);
  cursor: pointer;
}

.mode-tag.mode-tag--event {
  background: rgba(74, 90, 106, 0.12);
  text-decoration: none;
  text-transform: capitalize;
}

.mode-tag {
  display: inline-block;
  margin-left: 0.4rem;
  font-size: 0.68rem;
  font-weight: 600;
  padding: 0.05rem 0.5rem;
  border-radius: 999px;
  background: rgba(224, 151, 58, 0.2);
  color: var(--color-ink);
  white-space: nowrap;
}

.requirements {
  border: 0;
  padding: 0;
  margin: 0;
  min-width: 0;
}

.requirements legend {
  padding: 0;
  margin-bottom: 0.35rem;
}

.requirement-option {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  margin: 0 1rem 0.3rem 0;
  font-size: 0.85rem;
}

.field-hint {
  font-weight: 400;
  color: var(--color-slate);
}

.page-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 1rem;
  margin-bottom: 1.5rem;
}

.page-title {
  font-family: var(--font-display);
  font-weight: 700;
  margin: 0 0 0.35rem;
}

.page-lead {
  color: var(--color-slate);
  margin: 0;
  max-width: 60ch;
  font-size: 0.88rem;
}

.new-button {
  flex-shrink: 0;
  font-size: 0.85rem;
  font-weight: 600;
  padding: 0.5rem 1rem;
  color: var(--color-ink);
  background: var(--color-amber);
  border: none;
  border-radius: 8px;
  cursor: pointer;
  white-space: nowrap;
}

.new-shift-form {
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 10px;
  padding: 1.5rem;
  margin-bottom: 1.5rem;
  max-width: 900px;
}

.field-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
  gap: 1rem;
  margin-bottom: 1rem;
}

.field {
  display: block;
}

.field-input--text {
  min-height: 14rem;
  line-height: 1.5;
  resize: vertical;
}

.teams-row > td {
  background: var(--color-paper);
}

.teams-toggle {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
  width: 100%;
  padding: 0.2rem 0;
  background: none;
  border: none;
  font: inherit;
  font-size: 0.85rem;
  text-align: left;
  color: var(--color-ink);
  cursor: pointer;
}

.team-pill {
  padding: 0.12rem 0.6rem;
  border-radius: 999px;
  background: #fff;
  border: 1px solid var(--color-line);
  font-size: 0.78rem;
  font-weight: 600;
}

.team-pill--warn {
  border-color: rgba(181, 83, 63, 0.4);
  color: var(--color-danger);
}

.teams-hint {
  font-size: 0.8rem;
  color: var(--color-slate);
}

.teams-chevron {
  margin-left: auto;
  color: var(--color-slate);
}

.field--wide {
  grid-column: 1 / -1;
}

/* Modify form: three tidy rows — who/where, when and pay, rules. */
.edit-grid {
  grid-template-columns: repeat(12, minmax(0, 1fr));
}

.edit-grid > .field {
  grid-column: span 12;
}

.edit-grid > .span-6 { grid-column: span 6; }
.edit-grid > .span-4 { grid-column: span 4; }
.edit-grid > .span-3 { grid-column: span 3; }
.edit-grid > .span-2 { grid-column: span 2; }
.edit-grid > .field--wide { grid-column: 1 / -1; }

@media (max-width: 900px) {
  .edit-grid > .span-6,
  .edit-grid > .span-4,
  .edit-grid > .span-3,
  .edit-grid > .span-2 {
    grid-column: span 6;
  }
}

@media (max-width: 560px) {
  .edit-grid > .field {
    grid-column: 1 / -1;
  }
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
  padding: 0.55rem 0.7rem;
  font-size: 0.88rem;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  background: #fff;
  font-family: inherit;
}

.field-input:focus-visible {
  border-color: var(--color-amber);
  box-shadow: 0 0 0 3px rgba(224, 151, 58, 0.25);
  outline: none;
}

.form-error {
  color: var(--color-danger);
  background: rgba(181, 83, 63, 0.08);
  border: 1px solid rgba(181, 83, 63, 0.25);
  border-radius: 8px;
  padding: 0.6rem 0.75rem;
  font-size: 0.82rem;
  margin: 0 0 1rem;
}

.create-button {
  font-size: 0.85rem;
  font-weight: 600;
  padding: 0.55rem 1.1rem;
  color: var(--color-ink);
  background: var(--color-amber);
  border: none;
  border-radius: 8px;
  cursor: pointer;
}

.create-button:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}

.loading-note {
  color: var(--color-slate);
}

.shifts-table {
  width: 100%;
  border-collapse: collapse;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 10px;
  overflow: hidden;
}

.shifts-table th {
  text-align: left;
  font-size: 0.74rem;
  text-transform: uppercase;
  letter-spacing: 0.03em;
  color: var(--color-slate);
  padding: 0.75rem 1rem;
  border-bottom: 1px solid var(--color-line);
  background: var(--color-paper);
}

.shifts-table td {
  padding: 0.7rem 1rem;
  border-bottom: 1px solid var(--color-line);
  font-size: 0.85rem;
}

.shifts-table tr:last-child td {
  border-bottom: none;
}

.row-link {
  padding: 0;
  border: 0;
  background: none;
  font: inherit;
  color: inherit;
  text-align: left;
  cursor: pointer;
}

.row-link:hover {
  text-decoration: underline;
  color: var(--color-amber-dark);
}

.applied-chip {
  display: inline-block;
  margin-top: 0.2rem;
  padding: 0.1rem 0.5rem;
  border-radius: 999px;
  background: #fdebc8;
  color: #8a5a00;
  font-size: 0.74rem;
  font-weight: 700;
}

.confirmed-names {
  display: block;
  font-size: 0.74rem;
  color: var(--color-slate);
  margin-top: 0.15rem;
}

.status-chip {
  font-size: 0.74rem;
  font-weight: 600;
  padding: 0.15rem 0.55rem;
  border-radius: 999px;
  background: rgba(74, 90, 106, 0.12);
  color: var(--color-slate);
  text-transform: capitalize;
}

.status-chip--open {
  background: rgba(76, 139, 108, 0.15);
  color: var(--color-green);
}

.status-chip--awaiting_confirmation {
  background: rgba(212, 148, 58, 0.18);
  color: var(--color-amber-dark);
}

.status-chip--cancelled {
  background: rgba(181, 83, 63, 0.12);
  color: var(--color-danger);
}

.actions-cell {
  white-space: nowrap;
}

.text-action {
  background: none;
  border: none;
  padding: 0;
  margin-right: 0.9rem;
  color: var(--color-amber-dark);
  font-size: 0.8rem;
  font-weight: 600;
  cursor: pointer;
}

.text-action:last-child {
  margin-right: 0;
}

.text-action--danger {
  color: var(--color-danger);
}

.edit-form {
  background: var(--color-paper);
  border-radius: 8px;
  padding: 1.25rem;
  margin: 0.25rem 0;
}

.empty-note {
  color: var(--color-slate);
  font-style: italic;
  font-size: 0.85rem;
}

.applicants-panel {
  background: var(--color-paper);
  border-radius: 8px;
  padding: 1.25rem;
  margin: 0.25rem 0;
}

.applicants-heading {
  font-family: var(--font-display);
  font-size: 0.82rem;
  font-weight: 700;
  color: var(--color-slate);
  margin: 0 0 0.6rem;
}

.applicants-heading--spaced {
  margin-top: 1.25rem;
}

.applicant-list {
  display: flex;
  flex-direction: column;
  gap: 0.6rem;
}

.applicant-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  padding: 0.55rem 0.8rem;
}

.applicant-link {
  color: inherit;
  text-decoration: none;
  border-bottom: 1px dotted currentColor;
}

.applicant-link:hover {
  color: var(--color-amber-dark);
}

.error-link {
  display: inline-block;
  margin-left: 0.4rem;
  font-weight: 700;
  color: inherit;
  text-decoration: underline;
}

.applicant-name {
  font-size: 0.85rem;
  font-weight: 600;
  margin-right: 0.6rem;
}

.applicant-role {
  font-size: 0.76rem;
  color: var(--color-slate);
  margin-right: 0.6rem;
}

.applicant-status {
  font-size: 0.7rem;
  font-weight: 600;
  padding: 0.1rem 0.5rem;
  border-radius: 999px;
  background: rgba(74, 90, 106, 0.12);
  color: var(--color-slate);
  text-transform: capitalize;
}

.applicant-status--confirmed {
  background: rgba(76, 139, 108, 0.15);
  color: var(--color-green);
}

.applicant-status--waitlisted,
.applicant-status--pending {
  background: rgba(224, 151, 58, 0.18);
  color: var(--color-amber-dark);
}

.applicant-warning {
  display: block;
  font-size: 0.74rem;
  color: var(--color-danger);
  margin-top: 0.25rem;
}

.assign-button {
  flex-shrink: 0;
  font-size: 0.78rem;
  font-weight: 600;
  padding: 0.4rem 0.85rem;
  color: var(--color-ink);
  background: var(--color-amber);
  border: none;
  border-radius: 8px;
  cursor: pointer;
  white-space: nowrap;
}

.assign-button:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}

.remove-button {
  flex-shrink: 0;
  font-size: 0.78rem;
  font-weight: 600;
  padding: 0.4rem 0.85rem;
  color: var(--color-danger);
  background: #fff;
  border: 1px solid rgba(181, 83, 63, 0.35);
  border-radius: 8px;
  cursor: pointer;
  white-space: nowrap;
}

.remove-button:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}
</style>
