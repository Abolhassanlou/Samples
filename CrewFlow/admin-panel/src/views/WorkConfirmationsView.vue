<script setup>
// Accounting (work hours for now): what the workers handed in after a shift (start, end, break + the confirmation signed by the
// client). Correct the hours if they are wrong, then Approve: only then the shift counts as worked
// (pay, client billing) and the worker sees the hours under "Hours" in their app.
import { ref, reactive, onMounted, watch } from 'vue'
import AppShell from '@/components/layout/AppShell.vue'
import { fetchWorkConfirmations, approveWorkConfirmation, openWorkConfirmationFile } from '@/api/workConfirmations'

const tab = ref('submitted')
const rows = ref([])
const loading = ref(true)
const errorMessage = ref('')

// Editable copy per row: { start, end (datetime-local), pause, note }
const forms = reactive({})
const busy = reactive({})
const rowError = reactive({})

const pad = (n) => String(n).padStart(2, '0')
const toLocal = (iso) => {
  const d = new Date(iso)
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
}
const toIso = (local) => new Date(local).toISOString()

async function load() {
  loading.value = true
  errorMessage.value = ''
  try {
    rows.value = await fetchWorkConfirmations(tab.value)
    for (const row of rows.value) {
      forms[row.id] = { start: toLocal(row.started_at), end: toLocal(row.ended_at), pause: row.break_minutes, note: '' }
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
  try {
    await approveWorkConfirmation(row.id, {
      started_at: toIso(f.start),
      ended_at: toIso(f.end),
      break_minutes: Number(f.pause) || 0,
      admin_note: f.note || null,
    })
    await load()
  } catch (error) {
    rowError[row.id] = error.response?.data?.message || 'Could not approve this one.'
  } finally {
    busy[row.id] = false
  }
}

async function openFile(row) {
  try {
    await openWorkConfirmationFile(row.id)
  } catch {
    rowError[row.id] = 'Could not open the file.'
  }
}
</script>

<template>
  <AppShell>
    <h1 class="page-title">Accounting</h1>
    <p class="page-lead">
      Work hours: the hours workers handed in after a shift, with the confirmation signed by the client. Correct them if needed, then approve: only then the
      shift counts as worked and the worker sees the hours in their app.
    </p>

    <div class="tabs">
      <button type="button" class="tab" :class="{ 'tab--on': tab === 'submitted' }" @click="tab = 'submitted'">Waiting for approval</button>
      <button type="button" class="tab" :class="{ 'tab--on': tab === 'approved' }" @click="tab = 'approved'">Approved</button>
    </div>

    <p v-if="loading" class="note">Loading…</p>
    <p v-else-if="errorMessage" class="error-banner">{{ errorMessage }}</p>
    <p v-else-if="rows.length === 0" class="note">{{ tab === 'submitted' ? 'Nothing is waiting for approval.' : 'Nothing approved yet.' }}</p>

    <template v-if="!loading && !errorMessage">
      <div v-for="row in rows" :key="row.id" class="card">
        <div class="card-top">
          <div>
            <div class="worker">{{ row.worker_name }}</div>
            <div class="what">{{ title(row) }}</div>
            <div class="planned">Planned: {{ dateTime(row.scheduled_starts_at) }} – {{ time(row.scheduled_ends_at) }}</div>
          </div>
          <button v-if="row.has_file" type="button" class="ghost" @click="openFile(row)">Open confirmation</button>
          <span v-else class="nofile">No signed confirmation attached</span>
        </div>

        <template v-if="tab === 'submitted' && forms[row.id]">
          <div class="fields">
            <label class="field">Start<input v-model="forms[row.id].start" type="datetime-local" /></label>
            <label class="field">End<input v-model="forms[row.id].end" type="datetime-local" /></label>
            <label class="field field--small">Break (min)<input v-model="forms[row.id].pause" type="number" min="0" step="5" /></label>
          </div>
          <p class="sum" :class="{ 'sum--bad': netMinutes(row) <= 0 }">
            {{ netMinutes(row) > 0 ? `Worked: ${minutesText(netMinutes(row))}` : 'Check the times' }}
            <span v-if="changed(row)" class="changed"> · you changed what the worker handed in</span>
          </p>
          <div class="actions">
            <input v-model="forms[row.id].note" class="note-input" type="text" placeholder="Note for the worker (optional)" />
            <button type="button" class="primary" :disabled="busy[row.id] || netMinutes(row) <= 0" @click="approve(row)">
              {{ busy[row.id] ? 'Approving…' : 'Approve' }}
            </button>
          </div>
        </template>

        <template v-else>
          <p class="sum">
            {{ time(row.started_at) }} – {{ time(row.ended_at) }}<template v-if="row.break_minutes"> · break {{ row.break_minutes }} min</template>
            · <strong>{{ minutesText(row.hours * 60) }}</strong>
          </p>
          <p v-if="row.admin_note" class="planned">Note: {{ row.admin_note }}</p>
        </template>

        <p v-if="rowError[row.id]" class="error-text">{{ rowError[row.id] }}</p>
      </div>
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
