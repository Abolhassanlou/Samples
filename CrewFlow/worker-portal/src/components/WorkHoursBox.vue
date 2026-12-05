<script setup>
// The hours of one shift the worker is confirmed on, right where they see the shift: after the shift has
// started they hand in what they really worked — start, end, break — with the confirmation signed by
// the client (photo / PDF). The company approves (or corrects) it; then it counts and shows under "Hours".
// The signed confirmation is optional, and until the company approves, the worker can still change the
// hours or add / replace the file. Nothing is shown before the shift has started.
import { computed, reactive, ref, onMounted } from 'vue'
import { submitWorkConfirmation, updateWorkConfirmation, downloadWorkConfirmation } from '@/api/workConfirmations'
import { workHours, refreshWorkHours } from '@/utils/workHoursState'
import { formatTime, localDayKey } from '@/utils/eventGroups'

const props = defineProps({
  entry: { type: Object, required: true }, // the worker's assignment: { id, shift, ... }
})

onMounted(refreshWorkHours)

const row = computed(() => workHours.rows[props.entry.id] || null)
const state = computed(() => row.value?.state || null)

const open = ref(false)
const sending = ref(false)
const error = ref('')
const form = reactive({ start: '', end: '', pause: 0, file: null })

const hhmm = (iso) => {
  const d = new Date(iso)
  return `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`
}

function toggle() {
  if (!open.value) {
    // Prefilled with the planned hours — or, when editing, with what was handed in; the worker changes what differed.
    const editing = state.value === 'submitted' && row.value.started_at
    form.start = hhmm(editing ? row.value.started_at : row.value.starts_at)
    form.end = hhmm(editing ? row.value.ended_at : row.value.ends_at)
    form.pause = editing ? Number(row.value.break_minutes) || 0 : 0
    form.file = null
    error.value = ''
  }
  open.value = !open.value
}

function minutesText(total) {
  const h = Math.floor(total / 60)
  const m = Math.round(total % 60)
  return h ? (m ? `${h} h ${m} min` : `${h} h`) : `${m} min`
}

// Start and end as real dates: both counted from the shift's first day; an end before the start means after midnight.
const span = computed(() => {
  if (!row.value || !form.start || !form.end) return null
  const base = localDayKey(row.value.starts_at)
  const start = new Date(`${base}T${form.start}`)
  let end = new Date(`${base}T${form.end}`)
  if (!(start.getTime() > 0) || !(end.getTime() > 0)) return null
  if (end <= start) end = new Date(end.getTime() + 86400000)
  return { start, end }
})

const netMinutes = computed(() => (span.value ? (span.value.end - span.value.start) / 60000 - (Number(form.pause) || 0) : 0))
const canSend = computed(() => netMinutes.value > 0 && !sending.value)

async function send() {
  error.value = ''
  sending.value = true
  try {
    const payload = {
      startedAt: span.value.start.toISOString(),
      endedAt: span.value.end.toISOString(),
      breakMinutes: Number(form.pause) || 0,
      file: form.file,
    }
    if (state.value === 'submitted') await updateWorkConfirmation(row.value.confirmation_id, payload)
    else await submitWorkConfirmation(props.entry.id, payload)
    open.value = false
    await refreshWorkHours()
  } catch (e) {
    error.value = e.response?.data?.message || 'Could not hand in these hours.'
  } finally {
    sending.value = false
  }
}

function download() {
  downloadWorkConfirmation(row.value.confirmation_id, `work-confirmation-${props.entry.id}.${row.value.file_extension || 'pdf'}`)
}
</script>

<template>
  <div v-if="row && state !== 'upcoming'" class="hours">
    <!-- Handed in already: what it says (and, until the company approves, a way to change it) -->
    <template v-if="state === 'submitted' || state === 'approved'">
      <p class="done">
        <span class="badge" :class="state === 'approved' ? 'badge--done' : 'badge--wait'">
          {{ state === 'approved' ? 'Hours approved' : 'Hours handed in — waiting for the company' }}
        </span>
      </p>
      <p v-if="row.started_at" class="mine">
        {{ formatTime(row.started_at) }} – {{ formatTime(row.ended_at) }}<template v-if="row.break_minutes"> · break {{ row.break_minutes }} min</template>
        <template v-if="row.hours != null"> · <strong>{{ minutesText(Math.round(row.hours * 60)) }}</strong></template>
      </p>
      <p v-if="row.corrected" class="hint">The company corrected your hours.</p>
      <p v-if="row.admin_note" class="hint">{{ row.admin_note }}</p>
      <p v-if="!row.has_file" class="hint">No signed confirmation attached yet.</p>
      <button v-if="row.has_file" type="button" class="link" @click="download">Download confirmation</button>
    </template>

    <button v-if="state === 'todo' || state === 'submitted'" type="button" class="open" :class="{ 'open--on': open, 'open--edit': state === 'submitted' }" @click="toggle">
      {{ open ? 'Cancel' : state === 'todo' ? '⏱ Hand in your hours' : '✎ Change hours or file' }}
    </button>

    <div v-if="open" class="form">
      <div class="fields">
        <label class="field">Start<input v-model="form.start" type="time" /></label>
        <label class="field">End<input v-model="form.end" type="time" /></label>
        <label class="field">Break (min)<input v-model="form.pause" type="number" min="0" step="5" /></label>
      </div>
      <p class="sum" :class="{ 'sum--bad': netMinutes <= 0 }">
        {{ netMinutes > 0 ? `Worked: ${minutesText(netMinutes)}` : 'Check the times' }}
      </p>
      <input type="file" accept=".pdf,.jpg,.jpeg,.png" class="file" @change="form.file = $event.target.files[0] || null" />
      <p class="hint">
        The confirmation signed by the client (photo or PDF) is optional — you can add it later.
        <template v-if="state === 'submitted' && row.has_file">A new file replaces the current one.</template>
      </p>
      <button type="button" class="send" :disabled="!canSend" @click="send">
        {{ sending ? 'Saving…' : state === 'todo' ? 'Hand in' : 'Save changes' }}
      </button>
      <p v-if="error" class="error">{{ error }}</p>
    </div>
  </div>
</template>

<style scoped>
.hours {
  width: 100%;
  padding-top: 0.5rem;
  border-top: 1px dashed var(--color-line);
}

.open {
  width: 100%;
  padding: 0.5rem 0.8rem;
  border: 1px solid var(--color-amber);
  border-radius: 8px;
  background: #fff;
  color: var(--color-amber-dark);
  font: inherit;
  font-size: 0.82rem;
  font-weight: 700;
  cursor: pointer;
}

.open--edit {
  margin-top: 0.5rem;
}

.open--on {
  border-color: var(--color-line);
  color: var(--color-slate);
}

.form {
  margin-top: 0.6rem;
}

.fields {
  display: flex;
  gap: 0.5rem;
}

.field {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
  font-size: 0.72rem;
  font-weight: 600;
  color: var(--color-slate);
}

.field input {
  width: 100%;
  box-sizing: border-box;
  padding: 0.4rem 0.45rem;
  font: inherit;
  font-size: 0.85rem;
  color: var(--color-ink);
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 8px;
}

.sum {
  margin: 0.5rem 0;
  font-size: 0.82rem;
  font-weight: 700;
  color: var(--color-green);
}

.sum--bad {
  color: var(--color-danger);
}

.file {
  width: 100%;
  box-sizing: border-box;
  font-size: 0.78rem;
  padding: 0.4rem 0.5rem;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  background: #fff;
}

.hint {
  margin: 0.3rem 0 0;
  font-size: 0.74rem;
  color: var(--color-slate);
}

.send {
  width: 100%;
  margin-top: 0.6rem;
  padding: 0.6rem;
  border: none;
  border-radius: 8px;
  background: var(--color-amber);
  color: var(--color-ink);
  font: inherit;
  font-size: 0.88rem;
  font-weight: 700;
  cursor: pointer;
}

.send:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.error {
  margin: 0.4rem 0 0;
  font-size: 0.78rem;
  color: var(--color-danger);
}

.done {
  margin: 0 0 0.3rem;
}

.badge {
  display: inline-block;
  font-size: 0.7rem;
  font-weight: 600;
  padding: 0.12rem 0.5rem;
  border-radius: 999px;
}

.badge--wait {
  background: rgba(224, 151, 58, 0.18);
  color: var(--color-amber-dark);
}

.badge--done {
  background: rgba(76, 139, 108, 0.15);
  color: var(--color-green);
}

.mine {
  margin: 0;
  font-size: 0.82rem;
  color: var(--color-ink);
}

.link {
  margin-top: 0.3rem;
  padding: 0;
  background: none;
  border: none;
  font: inherit;
  font-size: 0.8rem;
  font-weight: 600;
  color: var(--color-amber-dark);
  cursor: pointer;
}
</style>
