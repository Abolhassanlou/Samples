<script setup>
// One day of an event, in the event's list of days (the group comes from splitByDay()).
// mode 'available': apply for it (or join the waiting list when it is full).
// mode 'mine': the worker's own shifts of that day, with Confirm when the company waits for an answer.
import { computed } from 'vue'
import { eventDates, formatHours, groupName, isShiftOver, untilLabel } from '@/utils/eventGroups'

const props = defineProps({
  day: { type: Object, required: true }, // one day, from splitByDay()
  mode: { type: String, default: 'available' },
  busyKey: { type: String, default: null },
})
const emit = defineEmits(['open', 'confirm', 'withdraw', 'cancel'])

const shiftOf = (entry) => (props.mode === 'mine' ? entry.shift : entry)

const isFull = (shift) =>
  shift.positions?.length
    ? shift.positions.every((p) => (p.confirmed_count ?? 0) >= (p.quantity_needed ?? 0))
    : (shift.confirmed_count ?? 0) >= (shift.quantity_needed ?? 0)

// Nothing left on this day (available mode): the worker can still join the waiting list.
const full = computed(() => props.mode === 'available' && props.day.entries.every((s) => isFull(s)))

const items = computed(() => props.day.entries)
const toConfirm = computed(() => items.value.filter((i) => i.kind === 'assignment' && i.status !== 'confirmed'))
const confirmedCount = computed(() => items.value.filter((i) => i.kind === 'assignment' && i.status === 'confirmed').length)
const changed = computed(() => items.value.some((i) => i.change_note))

// Interests nobody has answered yet can be taken back; a confirmed day that has not started can be called off with a reason.
const toWithdraw = computed(() => items.value.filter((i) => i.kind === 'interest'))
// (a shift that has already started cannot be called off any more)
const hasStarted = (i) => !!i.shift?.starts_at && new Date(i.shift.starts_at) <= new Date()
const upcomingConfirmed = computed(() => items.value.filter((i) => i.kind === 'assignment' && i.status === 'confirmed' && !hasStarted(i)))
const cancelAsked = computed(() => upcomingConfirmed.value.some((i) => i.cancellation_requested))
// (more than one confirmed shift on a day: each one has its own button inside the day)
const toCancel = computed(() => (upcomingConfirmed.value.length === 1 && !cancelAsked.value ? upcomingConfirmed.value[0] : null))
const hasActions = computed(() => props.mode === 'mine' && (toConfirm.value.length || toWithdraw.value.length || toCancel.value || cancelAsked.value))
const withdrawing = computed(() => props.busyKey === `withdraw-all-${props.day.key}` || toWithdraw.value.some((i) => props.busyKey === `withdraw-${i.id}`))

const label = computed(() => {
  if (props.mode === 'available') return full.value ? 'No spots left' : 'Express interest for job'
  if (toConfirm.value.length) return 'Awaiting your confirmation'
  if (confirmedCount.value) return 'Confirmed'
  return 'Interest pending'
})

const labelClass = computed(() => {
  if (props.mode === 'available') return full.value ? 'label--full' : ''
  if (toConfirm.value.length) return 'label--pending'
  return confirmedCount.value ? 'label--confirmed' : ''
})

const weekday = computed(() => props.day.weekday || '')
const until = computed(() => (props.day.entries.every((e) => isShiftOver(e.shift || e)) ? 'Finished' : untilLabel(props.day.first)))

// One line per shift of the day: the group, its hours, and how full it is (or the worker's role).
const MAX_LINES = 3
const lines = computed(() =>
  items.value.slice(0, MAX_LINES).map((entry) => {
    const shift = shiftOf(entry)
    return {
      id: `${entry.kind ?? ''}${entry.id}`,
      name: groupName(shift, props.day.title) || entry.role_name || '',
      time: formatHours(shift),
      fill: props.mode === 'available' ? `${entry.confirmed_count ?? 0}/${entry.quantity_needed ?? 0}` : entry.role_name || '',
    }
  }),
)
const moreLines = computed(() => Math.max(0, items.value.length - MAX_LINES))

const confirming = computed(() => toConfirm.value.some((i) => props.busyKey === `confirm-${i.id}`) || props.busyKey === `confirm-all-${props.day.key}`)
</script>

<template>
  <div class="day-card" :class="{ 'day-card--changed': changed }">
    <button type="button" class="tap" @click="emit('open', day)">
      <div class="top">
        <span class="label" :class="labelClass">{{ label }}</span>
        <span class="until">{{ until }}</span>
      </div>
      <h3 class="title">{{ day.title }}</h3>
      <p class="dates"><span class="weekday">{{ weekday }}</span>{{ eventDates(day) }}</p>

      <ul class="lines">
        <li v-for="line in lines" :key="line.id" class="line">
          <span v-if="line.name" class="line-name">{{ line.name }}</span>
          <span class="line-time">{{ line.time }}</span>
          <span v-if="line.fill" class="line-fill">{{ line.fill }}</span>
        </li>
        <li v-if="moreLines" class="line line--more">+ {{ moreLines }} more</li>
      </ul>

      <p v-if="day.location" class="where">📍 {{ day.location }}</p>
      <p v-if="full" class="waitlist">Join the waitlist</p>
      <p v-if="changed" class="changed-note">⚠ Updated — open it to see what changed</p>

      <span class="go" aria-hidden="true">
        <svg v-if="full" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M3 12h9M8 7l5 5-5 5M15 8h6M15 12h6M15 16h6" />
        </svg>
        <svg v-else viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M5 12h14M13 6l6 6-6 6" />
        </svg>
      </span>
    </button>

    <div v-if="hasActions" class="actions">
      <button v-if="toConfirm.length" type="button" class="confirm" :disabled="confirming" @click="emit('confirm', toConfirm, day.key)">
        {{ confirming ? 'Confirming…' : 'Confirm' }}
      </button>
      <button v-if="toWithdraw.length" type="button" class="withdraw" :disabled="withdrawing" @click="emit('withdraw', toWithdraw, day.key)">
        {{ withdrawing ? 'Withdrawing…' : 'Withdraw my interest' }}
      </button>
      <button v-if="toCancel" type="button" class="withdraw" @click="emit('cancel', toCancel)">I can't come</button>
      <p v-if="cancelAsked" class="asked">Cancellation requested — waiting for the company</p>
    </div>
  </div>
</template>

<style scoped>
.day-card {
  position: relative;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 12px;
}

.day-card.day-card--changed {
  border-color: var(--color-amber);
  border-width: 2px;
}

.tap {
  display: block;
  width: 100%;
  text-align: left;
  background: none;
  border: none;
  padding: 0.9rem 4.4rem 0.9rem 1rem;
  font-family: inherit;
  cursor: pointer;
}

.top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.6rem;
  margin: 0 -3.4rem 0.3rem 0;
}

.label {
  font-size: 0.78rem;
  font-weight: 600;
  color: var(--color-amber-dark);
}

.label--full {
  color: var(--color-danger);
}

.label--pending {
  color: var(--color-amber-dark);
}

.label--confirmed {
  color: var(--color-green);
}

.until {
  font-size: 0.78rem;
  font-weight: 600;
  color: var(--color-slate);
  white-space: nowrap;
}

.title {
  margin: 0 0 0.5rem;
  font-family: var(--font-display);
  font-size: 1.2rem;
  font-weight: 700;
  color: var(--color-ink);
}

.dates,
.where {
  margin: 0.15rem 0;
  font-size: 0.82rem;
  color: var(--color-slate);
}

.dates {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  font-size: 1rem;
  font-weight: 700;
  color: var(--color-ink);
}

.weekday {
  padding: 0.2rem 0.6rem;
  border-radius: 8px;
  background: rgba(74, 90, 106, 0.12);
  font-size: 0.85rem;
  font-weight: 700;
  color: var(--color-slate);
}

.lines {
  list-style: none;
  margin: 0.4rem 0 0.2rem;
  padding: 0;
}

.line {
  display: flex;
  align-items: baseline;
  gap: 0.5rem;
  flex-wrap: wrap;
  margin: 0.15rem 0;
  font-size: 0.85rem;
  color: var(--color-ink);
}

.line-name {
  font-weight: 700;
}

.line-time {
  font-weight: 600;
  color: var(--color-slate);
}

.line-fill,
.line--more {
  font-size: 0.78rem;
  color: var(--color-slate);
}

.waitlist {
  margin: 0.3rem 0 0;
  font-size: 0.85rem;
  font-weight: 700;
  color: var(--color-ink);
}

.changed-note {
  margin: 0.4rem 0 0;
  font-size: 0.78rem;
  font-weight: 600;
  color: var(--color-amber-dark);
}

.go {
  position: absolute;
  right: 0.9rem;
  top: 50%;
  width: 2.8rem;
  height: 2.8rem;
  margin-top: -1.4rem;
  display: flex;
  align-items: center;
  justify-content: center;
  border: 2px solid var(--color-amber);
  border-radius: 50%;
  color: var(--color-amber-dark);
}

.go svg {
  width: 1.3rem;
  height: 1.3rem;
}

.actions {
  display: flex;
  flex-direction: column;
  gap: 0.4rem;
  padding: 0 1rem 0.9rem;
}

.withdraw {
  width: 100%;
  padding: 0.55rem 0.9rem;
  border: 1px solid var(--color-danger);
  border-radius: 8px;
  background: #fff;
  color: var(--color-danger);
  font: inherit;
  font-size: 0.85rem;
  font-weight: 700;
  cursor: pointer;
}

.withdraw:disabled {
  opacity: 0.6;
  cursor: default;
}

.asked {
  margin: 0;
  font-size: 0.8rem;
  font-weight: 600;
  color: var(--color-amber-dark);
}

.confirm {
  width: 100%;
  padding: 0.6rem 0.9rem;
  border: 1px solid var(--color-green);
  border-radius: 8px;
  background: var(--color-green);
  color: #fff;
  font: inherit;
  font-size: 0.88rem;
  font-weight: 700;
  cursor: pointer;
}

.confirm:disabled {
  opacity: 0.6;
  cursor: default;
}
</style>
