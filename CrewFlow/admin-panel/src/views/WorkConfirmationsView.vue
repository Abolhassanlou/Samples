<script setup>
// Accounting (work hours for now): what the workers handed in after a shift (start, end, break + the confirmation signed by the
// client). Correct the hours if they are wrong, then Approve: only then the shift counts as worked
// (pay, client billing) and the worker sees the hours under "Hours" in their app.
// "Not handed in": shifts that started where the worker handed in nothing — the company enters the hours itself.
// Every list can be grouped by worker or by event.
import { ref, reactive, computed, onMounted, watch } from 'vue'
import AppShell from '@/components/layout/AppShell.vue'
import WorkCostsPanel from '@/components/WorkCostsPanel.vue'
import { fetchWorkConfirmations, fetchMissingWorkHours, approveWorkConfirmation, correctApprovedHours, enterWorkHours, openWorkConfirmationFile } from '@/api/workConfirmations'

const tab = ref('submitted') // submitted | missing | approved | costs
const rows = ref([])
const loading = ref(true)
const errorMessage = ref('')

let savedGroup = 'worker'
try {
  savedGroup = localStorage.getItem('accounting.groupBy') === 'event' ? 'event' : 'worker'
} catch {
  /* storage not available — fine */
}
const groupBy = ref(savedGroup)
watch(groupBy, (v) => {
  try {
    localStorage.setItem('accounting.groupBy', v)
  } catch {
    /* ignore */
  }
})

// Editable copy per row: { start, end (datetime-local), pause, note }
const forms = reactive({})
const busy = reactive({})
const editing = reactive({}) // approved rows being corrected
const rowError = reactive({})

const pad = (n) => String(n).padStart(2, '0')
const toLocal = (iso) => {
  const d = new Date(iso)
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
}
const toIso = (local) => new Date(local).toISOString()

async function load() {
  if (tab.value === 'costs') {
    // the costs panel loads itself
    rows.value = []
    loading.value = false
    return
  }
  loading.value = true
  errorMessage.value = ''
  try {
    if (tab.value === 'missing') {
      rows.value = (await fetchMissingWorkHours()).map((r) => ({ ...r, id: `m${r.assignment_id}` }))
      for (const row of rows.value) {
        forms[row.id] = { start: toLocal(row.scheduled_starts_at), end: toLocal(row.scheduled_ends_at), pause: 0, note: '' }
      }
    } else {
      rows.value = await fetchWorkConfirmations(tab.value)
      for (const row of rows.value) {
        forms[row.id] = { start: toLocal(row.started_at), end: toLocal(row.ended_at), pause: row.break_minutes, note: row.admin_note || '' }
      }
    }
  } catch {
    errorMessage.value = 'Could not load the work hours.'
  } finally {
    loading.value = false
  }
}

onMounted(load)
watch(tab, load)

const dateTime = (iso) => new Date(iso).toLocaleString(undefined, { weekday: 'short', day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' })
const time = (iso) => new Date(iso).toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' })
const title = (row) => [row.event_title, row.shift_title].filter(Boolean).filter((t, i, a) => a.indexOf(t) === i).join(' · ')

function minutesText(total) {
  const h = Math.floor(total / 60)
  const m = Math.round(total % 60)
  return h ? (m ? `${h} h ${m} min` : `${h} h`) : `${m} min`
}

function netMinutes(row) {
  const f = forms[row.id]
  if (!f?.start || !f?.end) return 0
  return (new Date(f.end) - new Date(f.start)) / 60000 - (Number(f.pause) || 0)
}

const changed = (row) => {
  const f = forms[row.id]
  return (
    tab.value === 'submitted' &&
    f &&
    (toIso(f.start) !== new Date(row.submitted_started_at).toISOString() ||
      toIso(f.end) !== new Date(row.submitted_ended_at).toISOString() ||
      (Number(f.pause) || 0) !== row.submitted_break_minutes)
  )
}

async function approve(row) {
  const f = forms[row.id]
  busy[row.id] = true
  rowError[row.id] = ''
  const payload = {
    started_at: toIso(f.start),
    ended_at: toIso(f.end),
    break_minutes: Number(f.pause) || 0,
    admin_note: f.note || null,
  }
  try {
    if (tab.value === 'missing') await enterWorkHours(row.assignment_id, payload)
    else if (tab.value === 'approved') await correctApprovedHours(row.id, payload)
    else await approveWorkConfirmation(row.id, payload)
    editing[row.id] = false
    await load()
  } catch (error) {
    rowError[row.id] = error.response?.data?.message || 'Could not save these hours.'
  } finally {
    busy[row.id] = false
  }
}

function startCorrection(row) {
  forms[row.id] = { start: toLocal(row.started_at), end: toLocal(row.ended_at), pause: row.break_minutes, note: row.admin_note || '' }
  rowError[row.id] = ''
  editing[row.id] = true
}

const wasCorrected = (row) =>
  new Date(row.started_at).getTime() !== new Date(row.submitted_started_at).getTime() ||
  new Date(row.ended_at).getTime() !== new Date(row.submitted_ended_at).getTime() ||
  (Number(row.break_minutes) || 0) !== (Number(row.submitted_break_minutes) || 0)

async function openFile(row) {
  try {
    await openWorkConfirmationFile(row.id)
  } catch {
    rowError[row.id] = 'Could not open the file.'
  }
}

// ---- grouping: by worker or by event --------------------------------------------------------

const rowMinutes = (row) => (tab.value === 'approved' && !editing[row.id] ? Number(row.hours || 0) * 60 : Math.max(0, netMinutes(row)))

const groups = computed(() => {
  const byWorker = groupBy.value === 'worker'
  const map = new Map()
  for (const row of rows.value) {
    const label = (byWorker ? row.worker_name : row.event_title) || (byWorker ? 'Unknown worker' : 'No event')
    if (!map.has(label)) map.set(label, [])
    map.get(label).push(row)
  }
  return [...map.entries()]
    .sort((a, b) => a[0].localeCompare(b[0]))
    .map(([label, items]) => ({
      label,
      items: items.sort((a, b) => new Date(a.scheduled_starts_at) - new Date(b.scheduled_starts_at)),
      minutes: items.reduce((sum, r) => sum + rowMinutes(r), 0),
    }))
})

const emptyText = computed(
  () => ({ submitted: 'Nothing is waiting for approval.', missing: 'Every started shift has hours.', approved: 'Nothing approved yet.' })[tab.value],
)
const actionText = computed(() => ({ missing: 'Enter & approve', approved: 'Save correction' })[tab.value] || 'Approve')
</script>

<template>
  <AppShell>
    <h1 class="page-title">Accounting</h1>
    <p class="page-lead">
      Work hours: the hours workers handed in after a shift, with the confirmation signed by the client. Correct them if needed, then approve: only then the
      shift counts as worked and the worker sees the hours in their app. If a worker handed in nothing, enter the hours yourself under “Not handed in”.
    </p>

    <div class="bar">
      <div class="tabs">
        <button type="button" class="tab" :class="{ 'tab--on': tab === 'submitted' }" @click="tab = 'submitted'">Waiting for approval</button>
        <button type="button" class="tab" :class="{ 'tab--on': tab === 'missing' }" @click="tab = 'missing'">Not handed in</button>
        <button type="button" class="tab" :class="{ 'tab--on': tab === 'approved' }" @click="tab = 'approved'">Approved</button>
        <button type="button" class="tab" :class="{ 'tab--on': tab === 'costs' }" @click="tab = 'costs'">Monthly costs</button>
      </div>
      <div v-if="tab !== 'costs'" class="group-switch" role="group" aria-label="Group by">
        <span class="group-label">Group by</span>
        <button type="button" class="seg" :class="{ 'seg--on': groupBy === 'worker' }" @click="groupBy = 'worker'">Worker</button>
        <button type="button" class="seg" :class="{ 'seg--on': groupBy === 'event' }" @click="groupBy = 'event'">Event</button>
      </div>
    </div>

    <WorkCostsPanel v-if="tab === 'costs'" />

    <template v-else>
    <p v-if="loading" class="note">Loading…</p>
    <p v-else-if="errorMessage" class="error-banner">{{ errorMessage }}</p>
    <p v-else-if="rows.length === 0" class="note">{{ emptyText }}</p>

    <template v-if="!loading && !errorMessage">
      <section v-for="group in groups" :key="group.label" class="group">
        <h2 class="group-head">
          <span>{{ group.label }}</span>
          <span class="group-meta">{{ group.items.length }} {{ group.items.length === 1 ? 'shift' : 'shifts' }} · {{ minutesText(group.minutes) }}</span>
        </h2>

        <div v-for="row in group.items" :key="row.id" class="card">
          <div class="card-top">
            <div>
              <div v-if="groupBy === 'event'" class="worker">{{ row.worker_name }}</div>
              <div class="what" :class="{ 'what--main': groupBy === 'worker' }">{{ groupBy === 'event' ? row.shift_title : title(row) }}</div>
              <div class="planned">Planned: {{ dateTime(row.scheduled_starts_at) }} – {{ time(row.scheduled_ends_at) }}</div>
            </div>
            <button v-if="row.has_file" type="button" class="ghost" @click="openFile(row)">Open confirmation</button>
            <span v-else-if="tab === 'missing'" class="no-file">Worker handed in nothing</span>
            <span v-else class="no-file">No signed confirmation attached</span>
          </div>

          <template v-if="(tab !== 'approved' || editing[row.id]) && forms[row.id]">
            <div class="fields">
              <label class="field">Start<input v-model="forms[row.id].start" type="datetime-local" /></label>
              <label class="field">End<input v-model="forms[row.id].end" type="datetime-local" /></label>
              <label class="field field--small">Break (min)<input v-model="forms[row.id].pause" type="number" min="0" step="5" /></label>
            </div>
            <p v-if="tab === 'submitted'" class="planned">
              Worker handed in: {{ time(row.submitted_started_at) }} – {{ time(row.submitted_ended_at) }}<template v-if="row.submitted_break_minutes"> · break {{ row.submitted_break_minutes }} min</template>
              — change start, end or break below if needed.
            </p>
            <p class="sum" :class="{ 'sum--bad': netMinutes(row) <= 0 }">
              {{ netMinutes(row) > 0 ? `Worked: ${minutesText(netMinutes(row))}` : 'Check the times' }}
              <span v-if="changed(row)" class="changed"> · you changed what the worker handed in</span>
              <span v-if="tab === 'missing'" class="changed"> · planned times — change them if the worker worked differently</span>
              <span v-if="tab === 'approved'" class="changed"> · the worker's pay and the client's bill follow the new hours</span>
            </p>
            <div class="actions">
              <input v-model="forms[row.id].note" class="note-input" type="text" placeholder="Note for the worker (optional)" />
              <button type="button" class="primary" :disabled="busy[row.id] || netMinutes(row) <= 0" @click="approve(row)">
                {{ busy[row.id] ? 'Saving…' : tab === 'submitted' ? (changed(row) ? 'Approve with changes' : 'Approve as handed in') : actionText }}
              </button>
              <button v-if="tab === 'approved'" type="button" class="ghost" @click="editing[row.id] = false">Cancel</button>
            </div>
          </template>

          <template v-else>
            <p class="sum">
              {{ time(row.started_at) }} – {{ time(row.ended_at) }}<template v-if="row.break_minutes"> · break {{ row.break_minutes }} min</template>
              · <strong>{{ minutesText(row.hours * 60) }}</strong>
            </p>
            <p v-if="wasCorrected(row)" class="planned">
              Worker handed in: {{ time(row.submitted_started_at) }} – {{ time(row.submitted_ended_at) }}<template v-if="row.submitted_break_minutes"> · break {{ row.submitted_break_minutes }} min</template>
            </p>
            <p v-if="row.admin_note" class="planned">Note: {{ row.admin_note }}</p>
            <button v-if="tab === 'approved'" type="button" class="ghost ghost--left" @click="startCorrection(row)">Correct hours</button>
          </template>

          <p v-if="rowError[row.id]" class="error-text">{{ rowError[row.id] }}</p>
        </div>
      </section>
    </template>
    </template>
  </AppShell>
</template>

<style scoped>
.page-title {
  font-family: var(--font-display);
  font-weight: 700;
  margin: 0 0 0.35rem;
}

.page-lead {
  color: var(--color-slate);
  margin: 0 0 1.5rem;
  max-width: 62ch;
}

.tabs {
  display: flex;
  gap: 0.5rem;
  margin-bottom: 1.2rem;
}

.tab {
  padding: 0.45rem 1rem;
  font: inherit;
  font-size: 0.85rem;
  font-weight: 600;
  color: var(--color-slate);
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 999px;
  cursor: pointer;
}

.tab--on {
  background: var(--color-amber);
  border-color: var(--color-amber);
  color: var(--color-ink);
}

.note {
  color: var(--color-slate);
}

.error-banner {
  color: var(--color-danger);
  background: rgba(181, 83, 63, 0.08);
  border: 1px solid rgba(181, 83, 63, 0.25);
  border-radius: 8px;
  padding: 0.75rem 1rem;
}

.error-text {
  margin: 0.6rem 0 0;
  font-size: 0.82rem;
  color: var(--color-danger);
}

.bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.8rem;
  max-width: 820px;
  margin-bottom: 1.2rem;
}

.bar .tabs {
  margin-bottom: 0;
  flex-wrap: wrap;
}

.group-switch {
  display: flex;
  align-items: center;
  gap: 0.3rem;
}

.group-label {
  margin-right: 0.3rem;
  font-size: 0.78rem;
  font-weight: 600;
  color: var(--color-slate);
}

.seg {
  padding: 0.35rem 0.85rem;
  font: inherit;
  font-size: 0.82rem;
  font-weight: 600;
  color: var(--color-slate);
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  cursor: pointer;
}

.seg--on {
  color: var(--color-ink);
  border-color: var(--color-amber);
  box-shadow: inset 0 0 0 1px var(--color-amber);
}

.group {
  margin-bottom: 1.6rem;
}

.group-head {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 1rem;
  max-width: 820px;
  margin: 0 0 0.6rem;
  padding-bottom: 0.35rem;
  font-family: var(--font-display);
  font-size: 1.05rem;
  font-weight: 700;
  border-bottom: 2px solid var(--color-line);
}

.group-meta {
  font-family: inherit;
  font-size: 0.8rem;
  font-weight: 600;
  color: var(--color-slate);
}

.what--main {
  font-weight: 700;
}

.ghost--left {
  margin-top: 0.6rem;
}

.no-file {
  flex-shrink: 0;
  font-size: 0.78rem;
  font-style: italic;
  color: var(--color-slate);
}

.card {
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 10px;
  padding: 1.1rem 1.25rem;
  margin-bottom: 0.9rem;
  max-width: 820px;
}

.card-top {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 1rem;
}

.worker {
  font-weight: 700;
}

.what {
  font-size: 0.9rem;
}

.planned {
  margin-top: 0.15rem;
  font-size: 0.8rem;
  color: var(--color-slate);
}

.fields {
  display: flex;
  flex-wrap: wrap;
  gap: 0.8rem;
  margin-top: 0.9rem;
}

.field {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  font-size: 0.75rem;
  font-weight: 600;
  color: var(--color-slate);
}

.field input {
  font: inherit;
  font-size: 0.88rem;
  font-weight: 400;
  color: var(--color-ink);
  padding: 0.45rem 0.6rem;
  border: 1px solid var(--color-line);
  border-radius: 8px;
}

.field--small input {
  width: 6rem;
}

.sum {
  margin: 0.8rem 0 0;
  font-size: 0.9rem;
  font-weight: 600;
}

.sum--bad {
  color: var(--color-danger);
}

.changed {
  font-weight: 600;
  color: var(--color-amber-dark);
}

.actions {
  display: flex;
  gap: 0.7rem;
  margin-top: 0.8rem;
}

.note-input {
  flex: 1;
  font: inherit;
  font-size: 0.85rem;
  padding: 0.45rem 0.7rem;
  border: 1px solid var(--color-line);
  border-radius: 8px;
}

.primary {
  padding: 0.5rem 1.3rem;
  font: inherit;
  font-size: 0.88rem;
  font-weight: 700;
  color: var(--color-ink);
  background: var(--color-amber);
  border: none;
  border-radius: 8px;
  cursor: pointer;
}

.primary:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.ghost {
  flex-shrink: 0;
  padding: 0.4rem 0.9rem;
  font: inherit;
  font-size: 0.82rem;
  font-weight: 600;
  color: var(--color-amber-dark);
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  cursor: pointer;
}
.nofile {
  font-size: 0.74rem;
  font-style: italic;
  color: var(--color-slate);
}
</style>
