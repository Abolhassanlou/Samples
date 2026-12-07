<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import AppShell from '@/components/layout/AppShell.vue'
import EventDaysPicker from '@/components/EventDaysPicker.vue'
import EventBlockEditor from '@/components/EventBlockEditor.vue'
import PolicyField from '@/components/PolicyField.vue'
import EventLocationFields from '@/components/EventLocationFields.vue'
import { uploadEventFile } from '@/api/eventFiles'
import DocumentRows from '@/components/DocumentRows.vue'
import { fetchCompanySettings } from '@/api/companySettings'
import { blankPlace, placeFromEvent, placePayload, placeProblem } from '@/utils/eventPlace'
import { fetchEvents, fetchEvent, fetchEventShifts, createEvent, updateEvent } from '@/api/events'
import { fetchShiftQualifications } from '@/api/shifts'
import { fetchBranches, fetchQualifications } from '@/api/workers'
import { toShiftPayload, blockProblem, blankBlock, groupsOf, withDays, blockFromShifts } from '@/utils/eventDays'

const router = useRouter()
const route = useRoute()

const events = ref([])
const branches = ref([])
const qualifications = ref([]) // the company's catalog — what a group can require
const loading = ref(true)
const loadError = ref('')

const view = ref('list') // list | new
const creating = ref(false)
const createError = ref('')

const form = ref(blankForm())
// The when/who of the event: first and last day, then the groups with their hours. One
// block is enough for most events; "More dates" adds another with its own dates and hours
// (26–28 Oct 08–16, then 30 Oct 20–02).
const blocks = ref([blankBlock()])

// What the company allows (Event settings → Location).
const enabledTypes = ref(['on_site', 'meeting_point', 'online'])
const requireAddress = ref(true)

const setDays = (index, days) => updateBlock(index, withDays(blocks.value[index], days))

// The dates changed: remember every day they describe, so a removed day can come back.
const setPattern = (index, all) => updateBlock(index, { all })

function blankForm() {
  return {
    title: '',
    branch_id: '',
    description: '',
    ...blankPlace(),
    requires_contract: false,
    rate_type: 'hourly',
    qualification_policy: 'strict',
    staffing_mode: 'open',
    visibility: 'draft', // who can see it once it is created
  }
}

function showNew() {
  duplicatedFrom.value = ''
  docRows.value = []
  view.value = 'new'
  blocks.value = [blankBlock()]
  createError.value = ''
}

// "Duplicate": the new-event form filled in like an existing event — title, place, description,
// the roles with their hours, rates and required skills. The dates are left empty (the admin picks
// the new ones) and nobody is copied: no applicants, no assigned workers.
// Files picked in the form are added right after the event is created (it has no id before that).
// Each line: a name for the workers + the file ("+ Add document"). Lines without a file are skipped.
const docRows = ref([])

const duplicating = ref(null)
const duplicatedFrom = ref('')
const duplicateError = ref('')

async function duplicateEvent(id) {
  duplicating.value = id
  duplicateError.value = ''
  try {
    const [event, shifts] = await Promise.all([fetchEvent(id), fetchEventShifts(id)])
    const live = shifts.filter((s) => s.status !== 'cancelled')
    const source = live.length ? live : shifts
    const rows = await Promise.all(source.map((s) => fetchShiftQualifications(s.id).catch(() => [])))
    const requirements = Object.fromEntries(source.map((s, i) => [s.id, rows[i].map((r) => r.qualification_id)]))

    const block = blockFromShifts(source, requirements, event.title, event.description || '')
    const first = source[0]

    form.value = {
      ...blankForm(),
      title: event.title,
      branch_id: event.branch_id || branches.value[0]?.id || '',
      description: event.description || '',
      ...placeFromEvent(event),
      requires_contract: Boolean(event.requires_contract),
      rate_type: first?.rate_type || 'hourly',
      qualification_policy: first?.qualification_policy || 'strict',
      staffing_mode: first?.staffing_mode || 'open',
      visibility: 'draft',
    }
    // The hours most days had (a day with different hours of its own is not carried over).
    const groups = block.groups.map(({ shiftIds, ...g }) => ({ ...g, key: Math.random().toString(36).slice(2) }))
    blocks.value = [{ ...blankBlock(), groups }]
    duplicatedFrom.value = event.title
    createError.value = ''
    view.value = 'new'
  } catch (error) {
    duplicateError.value = error.response?.data?.message || 'Could not copy this event. Check your connection and try again.'
  } finally {
    duplicating.value = null
  }
}

function updateBlock(index, patch) {
  blocks.value = blocks.value.map((b, i) => (i === index ? { ...b, ...patch } : b))
}

function addBlock() {
  blocks.value = [...blocks.value, blankBlock()]
}

function removeBlock(index) {
  blocks.value = blocks.value.filter((_, i) => i !== index)
}

onMounted(async () => {
  try {
    const [e, b, q] = await Promise.all([fetchEvents(), fetchBranches(), fetchQualifications()])
    events.value = e
    branches.value = b
    qualifications.value = q
    form.value.branch_id = b[0]?.id || ''
    try {
      const settings = await fetchCompanySettings()
      if (settings.event_location_types?.length) enabledTypes.value = settings.event_location_types
      requireAddress.value = settings.event_requires_address !== false
      if (!enabledTypes.value.includes(form.value.location_type)) form.value.location_type = enabledTypes.value[0]
    } catch {
      // Without the company's settings every kind of place is offered.
    }
    // Coming from "Duplicate" on an event's own page.
    if (route.query.duplicate) {
      const id = route.query.duplicate
      router.replace({ name: 'events' })
      await duplicateEvent(id)
    }
  } catch (error) {
    loadError.value = error.response?.data?.message || 'Could not load events. Check your connection and try again.'
  } finally {
    loading.value = false
  }
})

const VISIBILITY = {
  draft: { label: 'Draft', hint: 'Nobody sees it yet' },
  public: { label: 'Public', hint: 'Qualified workers see it and can apply' },
  private: { label: 'Admin assign', hint: 'Only the people you assigned see it' },
}

// Change who can see an event right from the list — no need to open it.
const changingId = ref(null)
const rowError = ref({ id: null, message: '' })

async function changeVisibility(e, visibility) {
  if (visibility === e.visibility) return
  changingId.value = e.id
  rowError.value = { id: null, message: '' }
  try {
    const updated = await updateEvent(e.id, { visibility })
    events.value = events.value.map((x) => (x.id === e.id ? { ...x, ...updated } : x))
  } catch (error) {
    rowError.value = { id: e.id, message: error.response?.data?.message || 'That did not work. Please try again.' }
  } finally {
    changingId.value = null
  }
}

const rows = computed(() =>
  events.value.map((e) => ({
    ...e,
    cancelled: e.shifts_count > 0 && e.active_shifts_count === 0,
  })),
)

// An old error must not outlive the thing it was about.
watch(blocks, () => { createError.value = '' }, { deep: true })

const shiftCount = computed(() =>
  blocks.value.reduce((sum, b) => sum + b.days.reduce((n, date) => n + groupsOf(b, date).length, 0), 0),
)

function dateRange(e) {
  if (!e.starts_at) return ''
  const fmt = { month: 'short', day: 'numeric', year: 'numeric' }
  const a = new Date(e.starts_at).toLocaleDateString(undefined, fmt)
  const b = new Date(e.ends_at).toLocaleDateString(undefined, fmt)
  return a === b ? a : `${a} – ${b}`
}

async function handleCreate() {
  createError.value = ''

  if (blocks.value.some((b) => b.days.length === 0)) {
    createError.value = 'Pick the date(s) of the event.'
    return
  }
  for (const [i, b] of blocks.value.entries()) {
    const problem = blockProblem(b)
    if (problem) {
      createError.value = blocks.value.length > 1 ? `Dates ${i + 1} — ${problem}` : problem
      return
    }
  }
  if (shiftCount.value > 366) {
    createError.value = `That makes ${shiftCount.value} shifts — an event can have at most 366. Shorten the dates or drop a group.`
    return
  }

  const placeIssue = placeProblem(form.value, { requireAddress: requireAddress.value })
  if (placeIssue) {
    createError.value = placeIssue
    return
  }

  creating.value = true
  try {
    const f = form.value
    const created = await createEvent({
      title: f.title.trim(),
      branch_id: f.branch_id,
      description: f.description || null,
      ...placePayload(f),
      requires_contract: f.requires_contract,
      rate_type: f.rate_type,
      qualification_policy: f.qualification_policy,
      staffing_mode: f.staffing_mode,
      visibility: f.visibility,
      shifts: blocks.value.flatMap((b) =>
        b.days.flatMap((date) => toShiftPayload([date], groupsOf(b, date), { eventTitle: f.title.trim(), rateType: f.rate_type, note: b.notes?.[date] || '' })),
      ),
    })
    let failed = 0
    for (const row of docRows.value.filter((r) => r.file)) {
      try {
        await uploadEventFile(created.id, row.file, row.title)
      } catch {
        failed += 1
      }
    }
    docRows.value = []
    router.push({ name: 'event', params: { id: created.id }, query: failed ? { filesFailed: failed } : {} })
  } catch (error) {
    const fieldErrors = error.response?.data?.errors
    createError.value = fieldErrors
      ? Object.values(fieldErrors).flat().join(' ')
      : error.response?.data?.message || 'Could not create this event. Please check the details and try again.'
  } finally {
    creating.value = false
  }
}
</script>

<template>
  <AppShell>
    <div class="page-header">
      <div>
        <h1 class="page-title">Events</h1>
        <p class="page-lead">
          One or more days of work. Create it as a draft, then publish it or assign people yourself.
        </p>
      </div>
      <div class="new-buttons">
        <button class="new-button new-button--ghost" :class="{ 'new-button--on': view === 'list' }" @click="view = 'list'">Event list</button>
        <button class="new-button" :class="{ 'new-button--on': view === 'new' }" @click="showNew">+ New event</button>
      </div>
    </div>

    <form v-if="view === 'new'" class="event-form" @submit.prevent="handleCreate">
      <p v-if="duplicatedFrom" class="duplicate-note">
        Copy of <strong>{{ duplicatedFrom }}</strong> — the place, description, roles, hours, rates and required skills are filled in.
        Pick the new dates; no workers are copied. The title is the same: change it if you like.
      </p>
      <div class="field-grid">
        <label class="field field--wide">
          <span class="field-label">Title</span>
          <input v-model="form.title" type="text" class="field-input" required />
        </label>
        <label class="field">
          <span class="field-label">Branch</span>
          <select v-model="form.branch_id" class="field-input" required>
            <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
          </select>
        </label>
        <EventLocationFields v-model="form" class="field--wide" :enabled-types="enabledTypes" :require-address="requireAddress" />
        <label class="field field--wide">
          <span class="field-label">Description</span>
          <textarea v-model="form.description" rows="10" class="field-input field-input--text"></textarea>
        </label>
      </div>

      <div class="file-pick">
        <span class="field-label">Documents <span class="optional">(optional — route plan, parking info, instructions …)</span></span>
        <DocumentRows v-model="docRows" />
        <p class="file-note">Workers see them in the job once their place on the event is confirmed. Up to 10 MB each.</p>
      </div>

      <section v-for="(block, i) in blocks" :key="block.key" class="block">
        <div v-if="blocks.length > 1" class="block-head">
          <h2 class="section-title">Dates {{ i + 1 }}</h2>
          <button type="button" class="link-button" @click="removeBlock(i)">Remove</button>
        </div>
        <h2 v-else class="section-title">When</h2>
        <EventDaysPicker
          :model-value="block.days"
          :chips="false"
          @update:model-value="setDays(i, $event)"
          @pattern="setPattern(i, $event)"
        />

        <h2 class="section-title">Who</h2>

        <EventBlockEditor :model-value="block" :qualifications="qualifications" :rate-type="form.rate_type" @update:model-value="blocks[i] = $event" />
      </section>

      <button type="button" class="add-block" @click="addBlock">+ More dates, other hours</button>

      <div class="field-grid field-grid--options">
        <label class="field">
          <span class="field-label">Rate type</span>
          <select v-model="form.rate_type" class="field-input">
            <option value="hourly">Hourly</option>
            <option value="fixed">Fixed per shift</option>
          </select>
        </label>
        <label class="field">
          <span class="field-label">Qualification policy</span>
          <PolicyField v-model="form.qualification_policy" />
        </label>
        <label class="field">
          <span class="field-label">Who fills it</span>
          <select v-model="form.staffing_mode" class="field-input">
            <option value="open">Open — workers apply, you pick</option>
            <option value="assign">You assign — the worker confirms</option>
          </select>
        </label>
      </div>

      <label class="check">
        <input v-model="form.requires_contract" type="checkbox" />
        Workers sign a placement notice (Überlassungsmitteilung) when assigned
      </label>

      <p v-if="createError" class="form-error" role="alert">{{ createError }}</p>
      <div class="form-actions">
        <label class="field create-visibility">
          <span class="field-label">Who can see it after you create it?</span>
          <select v-model="form.visibility" class="field-input">
            <option value="draft">Nobody yet — I'm still preparing it (draft)</option>
            <option value="private">Admin assign — only the people I assign</option>
            <option value="public">Everyone qualified — workers apply</option>
          </select>
        </label>
        <button type="submit" class="submit-button" :disabled="creating">
          {{ creating ? 'Creating…' : shiftCount > 1 ? `Create event (${shiftCount} shifts)` : 'Create event' }}
        </button>
      </div>
    </form>

    <template v-if="view === 'list'">
    <p v-if="loading" class="loading-note">Loading…</p>
    <p v-else-if="loadError" class="form-error" role="alert">{{ loadError }}</p>
    <p v-if="duplicateError" class="form-error" role="alert">{{ duplicateError }}</p>
    <p v-else-if="rows.length === 0" class="empty-note">No events yet. Create the first one.</p>

    <table v-else class="events-table">
      <thead>
        <tr>
          <th>Event</th>
          <th>When</th>
          <th>Days</th>
          <th>People</th>
          <th>Who can see it</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="e in rows" :key="e.id" :class="{ 'event-row--draft': e.visibility === 'draft' && !e.cancelled }" :title="e.visibility === 'draft' && !e.cancelled ? 'Not published — workers cannot see it yet' : undefined">
          <td>
            <router-link :to="{ name: 'event', params: { id: e.id } }" class="event-link">{{ e.title }}</router-link>
            <span v-if="e.cancelled" class="chip chip--cancelled">Cancelled</span>
          </td>
          <td>{{ dateRange(e) }}</td>
          <td>{{ e.active_shifts_count }}</td>
          <td>
            {{ e.filled_total ?? 0 }} of {{ e.needed_total ?? 0 }} filled
            <span v-if="e.applicants_count > 0" class="applied-chip">{{ e.applicants_count }} applied</span>
          </td>
          <td>
            <span v-if="e.cancelled" class="chip chip--draft">Cancelled</span>
            <select
              v-else
              class="visibility-select"
              :class="`chip--${e.visibility}`"
              :value="e.visibility"
              :disabled="changingId === e.id"
              :title="VISIBILITY[e.visibility]?.hint"
              @change="changeVisibility(e, $event.target.value)"
            >
              <option value="draft">Draft — nobody sees it</option>
              <option value="public">Public — workers apply</option>
              <option value="private">Admin assign — only assigned</option>
            </select>
            <span v-if="rowError.id === e.id" class="row-error" role="alert">{{ rowError.message }}</span>
          </td>
          <td class="actions-cell">
            <router-link :to="{ name: 'event', params: { id: e.id } }" class="text-action">Open</router-link>
            <button type="button" class="text-action text-action--button" :disabled="duplicating === e.id" @click="duplicateEvent(e.id)">
              {{ duplicating === e.id ? 'Copying…' : 'Duplicate' }}
            </button>
          </td>
        </tr>
      </tbody>
    </table>
    </template>
  </AppShell>
</template>

<style scoped>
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
  max-width: 64ch;
  font-size: 0.88rem;
}

.new-buttons {
  display: flex;
  gap: 0.6rem;
  flex-wrap: wrap;
}

.new-button.new-button--on {
  outline: 2px solid var(--color-ink);
  outline-offset: 2px;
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

.event-form {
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

.field--wide {
  grid-column: 1 / -1;
}

.field--double {
  grid-column: span 2;
}

.field-grid--options {
  margin-top: 1.25rem;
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

.check {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  font-size: 0.85rem;
  margin-bottom: 1.25rem;
}

.applied-chip {
  display: inline-block;
  margin-left: 0.4rem;
  padding: 0.1rem 0.5rem;
  border-radius: 999px;
  background: #fdebc8;
  color: #8a5a00;
  font-size: 0.74rem;
  font-weight: 700;
}

.block + .block {
  margin-top: 1.25rem;
  padding-top: 1rem;
  border-top: 1px solid var(--color-line);
}

.block-head {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
}

.link-button {
  border: 0;
  background: none;
  font: inherit;
  font-size: 0.82rem;
  font-weight: 600;
  color: var(--color-slate);
  text-decoration: underline;
  cursor: pointer;
}

.add-block {
  margin: 1rem 0;
  padding: 0.55rem 0.9rem;
  border: 1px dashed var(--color-slate);
  border-radius: 8px;
  background: none;
  font: inherit;
  font-size: 0.85rem;
  font-weight: 700;
  cursor: pointer;
}

.section-title {
  font-size: 1rem;
  margin: 1.5rem 0 0.75rem;
}

.form-actions {
  display: flex;
  align-items: center;
  gap: 1rem;
  margin-top: 1.25rem;
}

.submit-button {
  padding: 0.6rem 1.2rem;
  font: inherit;
  font-size: 0.9rem;
  font-weight: 600;
  color: var(--color-ink);
  background: var(--color-amber);
  border: none;
  border-radius: 8px;
  cursor: pointer;
}

.submit-button:disabled {
  opacity: 0.6;
  cursor: default;
}


.form-error {
  color: var(--color-danger);
  font-size: 0.85rem;
  margin: 0.75rem 0 0;
}

.loading-note,
.empty-note {
  color: var(--color-slate);
  font-size: 0.9rem;
}

.events-table {
  width: 100%;
  border-collapse: collapse;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 10px;
  overflow: hidden;
  font-size: 0.88rem;
}

.events-table th {
  text-align: left;
  font-size: 0.74rem;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: var(--color-slate);
  padding: 0.7rem 1rem;
  border-bottom: 1px solid var(--color-line);
}

.events-table td {
  padding: 0.75rem 1rem;
  border-bottom: 1px solid var(--color-line);
}

.events-table tr:last-child td {
  border-bottom: none;
}

/* An event that is not published yet (draft): pale yellow with diagonal stripes — "unfinished", and not the
   orange of "Admin assign". */
.events-table tr.event-row--draft td {
  background: repeating-linear-gradient(-45deg, rgba(250, 204, 21, 0.2) 0 10px, rgba(250, 204, 21, 0.08) 10px 20px);
}

.events-table tr.event-row--draft td:first-child {
  box-shadow: inset 4px 0 0 #d4b106;
}

.event-link {
  font-weight: 600;
  color: var(--color-ink);
  text-decoration: none;
}

.event-link:hover {
  text-decoration: underline;
}

.chip {
  display: inline-block;
  font-size: 0.74rem;
  font-weight: 600;
  padding: 0.15rem 0.6rem;
  border-radius: 999px;
  background: rgba(74, 90, 106, 0.12);
  color: var(--color-slate);
}

.chip.chip--public {
  background: rgba(76, 139, 108, 0.15);
  color: var(--color-green);
}

.chip.chip--private {
  background: rgba(212, 148, 58, 0.18);
  color: var(--color-amber-dark);
}

.create-visibility {
  display: block;
  max-width: 420px;
  margin-bottom: 1rem;
}

.visibility-select {
  max-width: 100%;
  padding: 0.25rem 0.5rem;
  border: 1px solid transparent;
  border-radius: 999px;
  font: inherit;
  font-size: 0.8rem;
  font-weight: 700;
  cursor: pointer;
  background: rgba(74, 90, 106, 0.12);
  color: var(--color-slate);
}

.visibility-select.chip--draft {
  background: #fff;
  border: 1px dashed #b39500;
  color: #7a6600;
}

.visibility-select.chip--public {
  background: rgba(76, 139, 108, 0.15);
  color: var(--color-green);
}

.visibility-select.chip--private {
  background: rgba(212, 148, 58, 0.18);
  color: var(--color-amber-dark);
}

.row-error {
  display: block;
  margin-top: 0.3rem;
  font-size: 0.78rem;
  color: #b4402f;
}

.chip.chip--cancelled {
  margin-left: 0.5rem;
  background: rgba(181, 83, 63, 0.12);
  color: var(--color-danger);
}

.actions-cell {
  white-space: nowrap;
  text-align: right;
}

.text-action {
  font-size: 0.82rem;
  font-weight: 600;
  color: var(--color-amber-dark);
  text-decoration: none;
}
.text-action--button {
  margin-left: 0.8rem;
  padding: 0;
  background: none;
  border: none;
  font-family: inherit;
  cursor: pointer;
}

.text-action--button:disabled {
  opacity: 0.5;
  cursor: default;
}

.file-pick {
  margin: 0 0 1.2rem;
}

.optional {
  font-weight: 400;
}

.file-note {
  margin: 0.4rem 0 0;
  font-size: 0.82rem;
  color: var(--color-slate);
}

.duplicate-note {
  margin: 0 0 1.2rem;
  padding: 0.75rem 1rem;
  background: var(--color-paper);
  border: 1px solid var(--color-line);
  border-radius: 8px;
  font-size: 0.88rem;
  color: var(--color-slate);
}

.new-button.new-button--ghost {
  background: #fff;
  border: 1px solid var(--color-line);
}

.new-button.new-button--on {
  outline: 2px solid var(--color-ink);
  outline-offset: 2px;
}
</style>
