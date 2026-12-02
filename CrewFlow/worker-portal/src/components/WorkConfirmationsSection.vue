<script setup>
// Work confirmations: for every shift the worker is confirmed on. After the shift the worker hands in the
// hours they really worked (start, end, break) together with the confirmation signed by the client; the
// company approves — or corrects — them, and only then they count (and show under "Hours").
import { ref, reactive, computed, onMounted } from 'vue'
import { fetchWorkConfirmations, submitWorkConfirmation, downloadWorkConfirmation } from '@/api/workConfirmations'
import { formatTime, localDayKey } from '@/utils/eventGroups'

const rows = ref([])
const loading = ref(true)
const loadError = ref('')

// One form per shift waiting for its hours: { start: 'HH:mm', end: 'HH:mm', pause: minutes, file }
const forms = reactive({})
const sending = reactive({})
const errors = reactive({})

const waiting = computed(() => rows.value.filter((r) => r.state === 'todo').length)

const hhmm = (iso) => {
  const d = new Date(iso)
  return `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`
}

async function load() {
  try {
    rows.value = await fetchWorkConfirmations()
    for (const row of rows.value) {
      // Prefilled with the planned hours — the worker changes what differed.
      if (row.state === 'todo' && !forms[row.assignment_id]) {
        forms[row.assignment_id] = { start: hhmm(row.starts_at), end: hhmm(row.ends_at), pause: 0, file: null }
      }
    }
    loadError.value = ''
  } catch {
    loadError.value = 'Could not load your work confirmations.'
  } finally {
    loading.value = false
  }
}

onMounted(load)

const title = (row) => row.event_title || row.shift_title
const day = (row) =>
  new Date(row.starts_at).toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })
const planned = (row) => `${formatTime(row.starts_at)} – ${formatTime(row.ends_at)}`

function minutesText(total) {
  const h = Math.floor(total / 60)
  const m = Math.round(total % 60)
  return h ? (m ? `${h} h ${m} min` : `${h} h`) : `${m} min`
}
const hoursText = (hours) => minutesText(Math.round(hours * 60))

// The start and end as real dates: both on the shift's day; an end before the start means after midnight.
function span(row, form) {
  const base = localDayKey(row.starts_at)
  const start = new Date(`${base}T${form.start}`)
  let end = new Date(`${base}T${form.end}`)
  if (!(start.getTime() > 0) || !(end.getTime() > 0)) return null
  if (end <= start) end = new Date(end.getTime() + 86400000)
  return { start, end }
}

function netMinutes(row) {
  const form = forms[row.assignment_id]
  const s = form && span(row, form)
  return s ? (s.end - s.start) / 60000 - (Number(form.pause) || 0) : 0
}

const canSend = (row) => netMinutes(row) > 0 && forms[row.assignment_id]?.file && !sending[row.assignment_id]

function pick(row, event) {
  forms[row.assignment_id].file = event.target.files[0] || null
}

async function send(row) {
  const form = forms[row.assignment_id]
  const s = span(row, form)
  errors[row.assignment_id] = ''
  sending[row.assignment_id] = true
  try {
    await submitWorkConfirmation(row.assignment_id, {
      startedAt: s.start.toISOString(),
      endedAt: s.end.toISOString(),
      breakMinutes: Number(form.pause) || 0,
      file: form.file,
    })
    await load()
  } catch (error) {
    errors[row.assignment_id] = error.response?.data?.message || 'Could not hand in these hours.'
  } finally {
    sending[row.assignment_id] = false
  }
}

function download(row) {
  downloadWorkConfirmation(row.confirmation_id, `work-confirmation-${row.assignment_id}.${row.file_extension || 'pdf'}`)
}

const BADGES = {
  todo: { text: 'Hand in your hours', cls: 'badge--todo' },
  submitted: { text: 'Waiting for the company', cls: 'badge--wait' },
  approved: { text: 'Approved', cls: 'badge--done' },
  upcoming: { text: 'Not yet', cls: 'badge--muted' },
}
</script>

<template>
  <div>
    <p v-if="loading" class="note">Loading…</p>
    <p v-else-if="loadError" class="error">{{ loadError }}</p>
    <p v-else-if="rows.length === 0" class="note">
      Nothing yet. Every shift you confirm appears here. After it, hand in the hours you worked with the confirmation signed by the client.
    </p>

    <template v-else>
      <p v-if="waiting" class="lead">{{ waiting }} {{ waiting === 1 ? 'shift is' : 'shifts are' }} waiting for your hours.</p>

      <div v-for="row in rows" :key="row.assignment_id" class="card" :class="{ 'card--muted': row.state === 'upcoming' }">
        <div class="top">
          <span class="name">{{ title(row) }}</span>
          <span class="badge" :class="BADGES[row.state].cls">{{ BADGES[row.state].text }}</span>
        </div>
        <p class="when">{{ day(row) }} · planned {{ planned(row) }}</p>

        <template v-if="row.state === 'todo' && forms[row.assignment_id]">
          <div class="fields">
            <label class="field">Start<input v-model="forms[row.assignment_id].start" type="time" /></label>
            <label class="field">End<input v-model="forms[row.assignment_id].end" type="time" /></label>
            <label class="field">Break (min)<input v-model="forms[row.assignment_id].pause" type="number" min="0" step="5" /></label>
          </div>
          <p class="sum" :class="{ 'sum--bad': netMinutes(row) <= 0 }">
            {{ netMinutes(row) > 0 ? `Worked: ${minutesText(netMinutes(row))}` : 'Check the times' }}
          </p>
          <div class="upload">
            <input type="file" accept=".pdf,.jpg,.jpeg,.png" class="file" @change="pick(row, $event)" />
            <button type="button" class="send" :disabled="!canSend(row)" @click="send(row)">
              {{ sending[row.assignment_id] ? 'Sending…' : 'Hand in' }}
            </button>
          </div>
          <p class="hint">Attach the confirmation signed by the client (photo or PDF).</p>
          <p v-if="errors[row.assignment_id]" class="error">{{ errors[row.assignment_id] }}</p>
        </template>

        <template v-else-if="row.state === 'submitted' || row.state === 'approved'">
          <p v-if="row.started_at" class="mine">
            {{ formatTime(row.started_at) }} – {{ formatTime(row.ended_at) }}<template v-if="row.break_minutes"> · break {{ row.break_minutes }} min</template>
            · <strong>{{ hoursText(row.hours) }}</strong>
          </p>
          <p v-else-if="row.hours != null" class="mine"><strong>{{ hoursText(row.hours) }}</strong></p>
          <p v-if="row.corrected" class="corrected">The company corrected your hours.</p>
          <p v-if="row.admin_note" class="hint">{{ row.admin_note }}</p>
          <button v-if="row.has_file" type="button" class="link" @click="download(row)">Download confirmation</button>
        </template>

        <p v-else-if="row.state === 'upcoming'" class="hint">You can hand in your hours after the shift has started.</p>
      </div>
    </template>
  </div>
</template>

<style scoped>
.note {
  margin: 0;
  font-size: 0.82rem;
  line-height: 1.5;
  color: var(--color-slate);
}

.lead {
  margin: 0 0 0.7rem;
  font-size: 0.82rem;
  font-weight: 600;
  color: var(--color-amber-dark);
}

.error {
  margin: 0.4rem 0 0;
  font-size: 0.76rem;
  color: var(--color-danger);
}

.hint {
  margin: 0.35rem 0 0;
  font-size: 0.74rem;
  color: var(--color-slate);
}

.card {
  border: 1px solid var(--color-line);
  border-radius: 8px;
  padding: 0.8rem;
  margin-bottom: 0.6rem;
}

.card--muted {
  opacity: 0.7;
}

.top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.6rem;
}

.name {
  font-size: 0.88rem;
  font-weight: 700;
  color: var(--color-ink);
}

.badge {
  flex-shrink: 0;
  font-size: 0.7rem;
  font-weight: 600;
  padding: 0.12rem 0.5rem;
  border-radius: 999px;
  white-space: nowrap;
}

.badge--todo {
  background: rgba(224, 151, 58, 0.18);
  color: var(--color-amber-dark);
}

.badge--wait,
.badge--muted {
  background: rgba(74, 90, 106, 0.12);
  color: var(--color-slate);
}

.badge--done {
  background: rgba(76, 139, 108, 0.15);
  color: var(--color-green);
}

.when {
  margin: 0.3rem 0 0.6rem;
  font-size: 0.78rem;
  color: var(--color-slate);
}

.fields {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 0.5rem;
}

.field {
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
  font-size: 0.72rem;
  font-weight: 600;
  color: var(--color-slate);
}

.field input {
  min-width: 0;
  font: inherit;
  font-size: 0.85rem;
  font-weight: 400;
  color: var(--color-ink);
  padding: 0.4rem 0.4rem;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  background: #fff;
}

.sum {
  margin: 0.5rem 0;
  font-size: 0.82rem;
  font-weight: 700;
  color: var(--color-ink);
}

.sum--bad {
  color: var(--color-danger);
}

.mine {
  margin: 0 0 0.4rem;
  font-size: 0.85rem;
  color: var(--color-ink);
}

.corrected {
  margin: 0 0 0.4rem;
  font-size: 0.76rem;
  font-weight: 600;
  color: var(--color-amber-dark);
}

.upload {
  display: flex;
  gap: 0.5rem;
}

.file {
  flex: 1;
  min-width: 0;
  font-size: 0.78rem;
  padding: 0.4rem 0.5rem;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  background: #fff;
}

.send {
  flex-shrink: 0;
  font-size: 0.78rem;
  font-weight: 600;
  padding: 0.4rem 0.75rem;
  color: var(--color-ink);
  background: var(--color-amber);
  border: none;
  border-radius: 8px;
  cursor: pointer;
}

.send:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.link {
  background: none;
  border: none;
  padding: 0;
  font-size: 0.8rem;
  font-weight: 600;
  color: var(--color-amber-dark);
  cursor: pointer;
}
</style>
