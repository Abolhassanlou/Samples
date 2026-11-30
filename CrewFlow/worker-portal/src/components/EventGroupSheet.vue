<script setup>
// An event opened from its card: description, where, and its days — each day with the
// shifts (groups) in it. 'available': apply per shift, or for all of them at once.
// 'mine': the worker's own shifts with their status; tapping one opens its usual details.
import { computed, ref } from 'vue'
import { byDay, eventDates, formatTime, groupName } from '@/utils/eventGroups'
import { rateLabel } from '@/utils/shiftFormat'

const props = defineProps({
  group: { type: Object, default: null }, // from groupByEvent(), or null (closed)
  mode: { type: String, default: 'available' },
  busyKey: { type: String, default: null },
  error: { type: String, default: '' },
})
const emit = defineEmits(['close', 'interest', 'interest-all', 'open-item'])

// In 'mine' mode an entry is { kind, status, shift, ... }; in 'available' it is the shift.
const shiftOf = (entry) => (props.mode === 'mine' ? entry.shift : entry)

const days = computed(() => (props.group ? byDay(props.group, shiftOf) : []))

// Shifts that can be applied for in one go (a shift with roles asks which role, so those are individual).
const plainShifts = computed(() =>
  props.group && props.mode === 'available' ? props.group.entries.filter((s) => !s.positions?.length) : [],
)

const description = computed(() => props.group?.description || '')

// A day opens when tapped; an event of one day shows it straight away.
const openDays = ref(new Set())
const isOpen = (day) => days.value.length === 1 || openDays.value.has(day.key)
function toggleDay(key) {
  const next = new Set(openDays.value)
  next.has(key) ? next.delete(key) : next.add(key)
  openDays.value = next
}

// What a day says: its own text, else the event's.
const textOf = (day) => day.note || description.value

// One line for a closed day: the hours, how many places, and the state of the worker's own shifts.
function summary(day) {
  const times = [...new Set(day.entries.map((e) => `${formatTime(shiftOf(e).starts_at)} – ${formatTime(shiftOf(e).ends_at)}`))]
  const hours = times.length === 1 ? times[0] : `${day.entries.length} shifts`
  if (props.mode !== 'available') return hours
  const filled = day.entries.reduce((n, e) => n + (e.confirmed_count || 0), 0)
  const needed = day.entries.reduce((n, e) => n + (e.quantity_needed || 0), 0)
  return `${hours} · ${filled}/${needed} filled`
}

function status(entry) {
  if (entry.kind === 'assignment') return entry.status === 'confirmed' ? ['Confirmed', 'confirmed'] : ['Awaiting your confirmation', 'pending']
  return entry.status === 'waitlisted' ? ['Waitlisted', 'waiting'] : ['Interest pending', 'waiting']
}

const name = (entry) => groupName(shiftOf(entry), props.group.title)
</script>

<template>
  <div v-if="group" class="overlay" @click.self="emit('close')">
    <div class="sheet">
      <div class="header">
        <h2 class="title">{{ group.title }}</h2>
        <button class="close" aria-label="Close" @click="emit('close')">✕</button>
      </div>

      <p class="dates">📅 {{ eventDates(group) }}</p>
      <p v-if="group.location" class="where">📍 {{ group.location }}</p>

      <p v-if="error" class="error" role="alert">{{ error }}</p>

      <button
        v-if="mode === 'available' && plainShifts.length > 1"
        class="all-button"
        :disabled="busyKey === `all-${group.eventId}`"
        @click="emit('interest-all', plainShifts, group.eventId)"
      >
        {{ busyKey === `all-${group.eventId}` ? 'Applying…' : `Express interest in all ${plainShifts.length} shifts` }}
      </button>

      <div v-for="day in days" :key="day.key" class="day">
        <button type="button" class="day-head" :class="{ 'day-head--open': isOpen(day) }" :aria-expanded="isOpen(day)" :disabled="days.length === 1" @click="toggleDay(day.key)">
          <span class="day-head-main">
            <span class="day-heading">{{ day.heading }}</span>
            <span class="day-summary">{{ summary(day) }}</span>
          </span>
          <span v-if="days.length > 1" class="day-chevron" aria-hidden="true">{{ isOpen(day) ? '▾' : '▸' }}</span>
        </button>

        <div v-if="isOpen(day)" class="day-body">
          <p v-if="textOf(day)" class="day-text">{{ textOf(day) }}</p>

        <div v-for="entry in day.entries" :key="`${entry.kind ?? ''}${entry.id}`" class="row">
          <component :is="mode === 'mine' ? 'button' : 'div'" class="row-main" @click="mode === 'mine' && emit('open-item', entry)">
            <span class="row-title">
              {{ name(entry) || 'Shift' }}
              <span class="row-time">{{ formatTime(shiftOf(entry).starts_at) }} – {{ formatTime(shiftOf(entry).ends_at) }}</span>
            </span>
            <span class="row-sub">
              <template v-if="mode === 'available'">{{ entry.confirmed_count }}/{{ entry.quantity_needed }} filled</template>
              <span v-if="rateLabel(shiftOf(entry))" class="rate">{{ rateLabel(shiftOf(entry)) }}</span>
            </span>
            <span v-if="mode === 'mine'" class="badge" :class="`badge--${status(entry)[1]}`">{{ status(entry)[0] }}</span>
            <span v-if="mode === 'mine' && entry.change_note" class="changed">⚠ Updated — {{ entry.change_note }}</span>
          </component>

          <template v-if="mode === 'available'">
            <div v-if="entry.positions?.length" class="positions">
              <div v-for="position in entry.positions" :key="position.id" class="position">
                <span>{{ position.role_name }} <span class="muted">({{ position.confirmed_count }}/{{ position.quantity_needed }})</span></span>
                <button
                  class="interest"
                  :disabled="busyKey === `${entry.id}-${position.id}`"
                  @click="emit('interest', entry, position.id)"
                >
                  {{ busyKey === `${entry.id}-${position.id}` ? 'Applying…' : 'Express interest' }}
                </button>
              </div>
            </div>
            <button
              v-else
              class="interest"
              :disabled="busyKey === `${entry.id}-none`"
              @click="emit('interest', entry)"
            >
              {{ busyKey === `${entry.id}-none` ? 'Applying…' : 'Express interest' }}
            </button>
          </template>
        </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.overlay {
  position: fixed;
  inset: 0;
  background: rgba(28, 37, 48, 0.5);
  display: flex;
  align-items: flex-end;
  z-index: 30;
}

.sheet {
  width: 100%;
  max-height: 88vh;
  overflow-y: auto;
  background: var(--color-paper);
  border-radius: 16px 16px 0 0;
  padding: 1.25rem 1.25rem calc(1.5rem + env(safe-area-inset-bottom));
}

.header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 0.75rem;
  margin-bottom: 0.5rem;
}

.title {
  font-family: var(--font-display);
  font-weight: 700;
  font-size: 1.15rem;
  margin: 0;
  color: var(--color-ink);
}

.close {
  flex-shrink: 0;
  width: 30px;
  height: 30px;
  border-radius: 50%;
  border: none;
  background: rgba(74, 90, 106, 0.12);
  color: var(--color-slate);
  cursor: pointer;
}

.dates,
.where {
  margin: 0.2rem 0;
  font-size: 0.88rem;
  color: var(--color-ink);
}

.dates {
  font-weight: 700;
}

.description {
  margin: 0.6rem 0;
  font-size: 0.88rem;
  line-height: 1.5;
  white-space: pre-wrap;
  color: var(--color-ink);
}

.error {
  margin: 0.75rem 0;
  color: var(--color-danger);
  background: rgba(181, 83, 63, 0.08);
  border: 1px solid rgba(181, 83, 63, 0.25);
  border-radius: 8px;
  padding: 0.6rem 0.8rem;
  font-size: 0.85rem;
}

.all-button {
  width: 100%;
  margin: 0.9rem 0 0.2rem;
  padding: 0.65rem;
  font: inherit;
  font-size: 0.85rem;
  font-weight: 700;
  color: var(--color-ink);
  background: var(--color-amber);
  border: none;
  border-radius: 8px;
  cursor: pointer;
}

.all-button:disabled,
.interest:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}

.day {
  margin-top: 1.1rem;
}

.day-heading {
  margin: 0 0 0.4rem;
  font-size: 0.72rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: var(--color-slate);
}

.row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.6rem;
  flex-wrap: wrap;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 10px;
  padding: 0.7rem 0.8rem;
  margin-bottom: 0.45rem;
}

.row-main {
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
  align-items: flex-start;
  flex: 1;
  min-width: 0;
  background: none;
  border: none;
  padding: 0;
  font: inherit;
  text-align: left;
  color: inherit;
}

button.row-main {
  cursor: pointer;
}

.row-title {
  font-size: 0.88rem;
  font-weight: 700;
  color: var(--color-ink);
}

.row-time {
  margin-left: 0.4rem;
  font-weight: 600;
  color: var(--color-slate);
}

.row-sub {
  font-size: 0.78rem;
  color: var(--color-slate);
}

.rate {
  margin-left: 0.5rem;
  font-weight: 700;
  color: var(--color-green);
}

.badge {
  font-size: 0.7rem;
  font-weight: 600;
  padding: 0.15rem 0.55rem;
  border-radius: 999px;
  background: rgba(74, 90, 106, 0.12);
  color: var(--color-slate);
}

.badge.badge--confirmed {
  background: rgba(76, 139, 108, 0.15);
  color: var(--color-green);
}

.badge.badge--pending {
  background: rgba(224, 151, 58, 0.18);
  color: var(--color-amber-dark);
}

.changed {
  font-size: 0.76rem;
  font-weight: 600;
  color: var(--color-amber-dark);
}

.interest {
  flex-shrink: 0;
  font-size: 0.78rem;
  font-weight: 600;
  padding: 0.4rem 0.8rem;
  color: var(--color-ink);
  background: var(--color-amber);
  border: none;
  border-radius: 8px;
  cursor: pointer;
  white-space: nowrap;
}

.positions {
  width: 100%;
  display: flex;
  flex-direction: column;
  gap: 0.4rem;
  padding-top: 0.5rem;
  border-top: 1px dashed var(--color-line);
}

.position {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.6rem;
  font-size: 0.85rem;
  font-weight: 600;
}

.muted {
  font-weight: 400;
  color: var(--color-slate);
}
.day-head {
  display: flex;
  width: 100%;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  padding: 0.7rem 0.85rem;
  border: 1px solid var(--color-line);
  border-radius: 10px;
  background: #fff;
  font-family: inherit;
  text-align: left;
  cursor: pointer;
}

.day-head:disabled {
  cursor: default;
}

.day-head.day-head--open {
  border-bottom-left-radius: 0;
  border-bottom-right-radius: 0;
}

.day-head-main {
  display: flex;
  flex-direction: column;
  gap: 0.15rem;
}

.day-head .day-heading {
  margin: 0;
}

.day-summary {
  font-size: 0.85rem;
  color: var(--color-ink);
}

.day-chevron {
  color: var(--color-slate);
}

.day-body {
  padding: 0.75rem 0.85rem 0.25rem;
  border: 1px solid var(--color-line);
  border-top: 0;
  border-radius: 0 0 10px 10px;
  background: var(--color-paper);
}

.day-text {
  margin: 0 0 0.75rem;
  font-size: 0.88rem;
  line-height: 1.45;
  white-space: pre-line;
  color: var(--color-ink);
}
</style>
