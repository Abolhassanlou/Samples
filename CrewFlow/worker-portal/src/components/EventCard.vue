<script setup>
// One card per EVENT in the Jobs list — a one-day event (arrow) or a multi-day one (the "stack"
// icon). Tapping it opens the event's days (or, for a one-day event, the day itself).
// mode 'available': what is still open to apply for.  mode 'mine': the worker's own shifts.
import { computed } from 'vue'
import { eventDates, isShiftOver, untilLabel } from '@/utils/eventGroups'

const props = defineProps({
  group: { type: Object, required: true }, // from groupByEvent()
  mode: { type: String, default: 'available' },
})
const emit = defineEmits(['open'])

const several = computed(() => props.group.dayCount > 1)

// The small tag on top: what the worker can do with it (open jobs) or what kind of event it is.
const label = computed(() => {
  if (props.mode === 'available') return several.value ? 'Multi-day job' : 'Express interest for job'
  return several.value ? 'Multi-day event' : 'One-day event'
})

// "TUE" — the weekday of the first day, as a small pill before the date.
const weekday = computed(() => new Date(props.group.first).toLocaleDateString(undefined, { weekday: 'short' }).toUpperCase())

// How long until the first day: "in 17 days", "Tomorrow", "Today" — or "Finished" for a job that is over
// (only a job the worker really worked and confirmed is still listed once it is).
const until = computed(() => (props.group.entries.every((e) => isShiftOver(e.shift || e)) ? 'Finished' : untilLabel(props.group.first)))

const items = computed(() => props.group.entries)
const count = (fn) => items.value.filter(fn).length

const awaiting = computed(() => count((i) => i.kind === 'assignment' && i.status !== 'confirmed'))
const confirmed = computed(() => count((i) => i.kind === 'assignment' && i.status === 'confirmed'))
const interested = computed(() => count((i) => i.kind === 'interest'))
const changed = computed(() => items.value.some((i) => i.change_note))

const badge = computed(() => {
  if (awaiting.value > 0) return { text: 'Awaiting your confirmation', cls: 'badge--pending' }
  if (confirmed.value > 0) return { text: 'Confirmed', cls: 'badge--confirmed' }
  return { text: 'Interest pending', cls: 'badge--waiting' }
})

const summary = computed(() => {
  const parts = []
  if (confirmed.value) parts.push(`${confirmed.value} confirmed`)
  if (awaiting.value) parts.push(`${awaiting.value} awaiting you`)
  if (interested.value) parts.push(`${interested.value} applied`)
  return parts.join(' · ')
})
</script>

<template>
  <button type="button" class="event-card" :class="{ 'event-card--changed': changed, 'event-card--stack': several }" @click="emit('open', group)">
    <div class="top">
      <span class="label">{{ label }}</span>
      <span class="until">{{ until }}</span>
    </div>
    <h3 class="title">{{ group.title }}</h3>
    <p class="dates"><span class="weekday">{{ weekday }}</span>{{ eventDates(group) }}</p>
    <p v-if="group.location" class="where">📍 {{ group.location }}</p>
    <p v-if="mode === 'mine'" class="state-line">
      <span class="badge" :class="badge.cls">{{ badge.text }}</span>
      <span v-if="summary" class="summary">{{ summary }}</span>
    </p>
    <p v-if="changed" class="changed-note">⚠ Updated — open it to see what changed</p>

    <span class="go" aria-hidden="true">
      <svg v-if="several" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
        <path d="M6 8h12M6 12h12M6 16h12" />
      </svg>
      <svg v-else viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <path d="M5 12h14M13 6l6 6-6 6" />
      </svg>
    </span>
  </button>
</template>

<style scoped>
.event-card {
  position: relative;
  display: block;
  width: 100%;
  text-align: left;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 12px;
  padding: 0.9rem 4.4rem 0.9rem 1rem;
  font-family: inherit;
  cursor: pointer;
}

/* a hint of a stack — a multi-day event holds several days */
.event-card.event-card--stack {
  box-shadow: 0 3px 0 -1px #fff, 0 4px 0 -1px var(--color-line), 0 7px 0 -2px #fff, 0 8px 0 -2px var(--color-line);
  margin-bottom: 0.6rem;
}

.event-card.event-card--changed {
  border-color: var(--color-amber);
  border-width: 2px;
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

.state-line {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.5rem;
  margin: 0.5rem 0 0;
}

.summary {
  font-size: 0.78rem;
  color: var(--color-slate);
}

.badge {
  font-size: 0.7rem;
  font-weight: 600;
  padding: 0.15rem 0.55rem;
  border-radius: 999px;
  background: rgba(74, 90, 106, 0.12);
  color: var(--color-slate);
  white-space: nowrap;
}

.badge.badge--confirmed {
  background: rgba(76, 139, 108, 0.15);
  color: var(--color-green);
}

.badge.badge--pending {
  background: rgba(224, 151, 58, 0.18);
  color: var(--color-amber-dark);
}

.changed-note {
  margin: 0.4rem 0 0;
  font-size: 0.78rem;
  font-weight: 600;
  color: var(--color-amber-dark);
}

/* the round button on the right: arrow = one day, lines = several days */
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
</style>
