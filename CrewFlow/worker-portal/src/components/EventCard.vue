<script setup>
// One card for a whole event (all its days and groups), in the Jobs list.
// mode 'available': what is still open to apply for.  mode 'mine': the worker's own shifts.
import { computed } from 'vue'
import { eventDates } from '@/utils/eventGroups'

const props = defineProps({
  group: { type: Object, required: true }, // from groupByEvent()
  mode: { type: String, default: 'available' },
})
const emit = defineEmits(['open'])

const label = computed(() => (props.group.dayCount > 1 ? 'Multi-day event' : 'One-day event'))

// "still 3 days" — what is left to apply for (available mode).
const remaining = computed(() => {
  const n = props.group.dayCount
  return `still ${n} ${n === 1 ? 'day' : 'days'}`
})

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
  <button class="event-card" :class="{ 'event-card--changed': changed }" @click="emit('open', group)">
    <div class="top">
      <span class="label">{{ label }}</span>
      <span v-if="mode === 'available'" class="remaining">{{ remaining }}</span>
      <span v-else class="badge" :class="badge.cls">{{ badge.text }}</span>
    </div>
    <h3 class="title">{{ group.title }}</h3>
    <p class="dates">📅 {{ eventDates(group) }}</p>
    <p v-if="group.location" class="where">📍 {{ group.location }}</p>
    <p v-if="mode === 'mine' && summary" class="summary">{{ summary }}</p>
    <p v-if="changed" class="changed-note">⚠ Updated — open it to see what changed</p>
    <span class="tap-hint">Tap for the days</span>
  </button>
</template>

<style scoped>
.event-card {
  display: block;
  width: 100%;
  text-align: left;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 12px;
  padding: 0.9rem 1rem;
  font-family: inherit;
  cursor: pointer;
  /* a hint of a stack — it holds several days */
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
  margin-bottom: 0.3rem;
}

.label {
  font-size: 0.7rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: var(--color-amber-dark);
}

.remaining {
  font-size: 0.72rem;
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

.title {
  margin: 0 0 0.35rem;
  font-family: var(--font-display);
  font-size: 1rem;
  font-weight: 700;
  color: var(--color-ink);
}

.dates,
.where,
.summary {
  margin: 0.15rem 0;
  font-size: 0.82rem;
  color: var(--color-slate);
}

.dates {
  font-weight: 700;
  color: var(--color-ink);
}

.changed-note {
  margin: 0.4rem 0 0;
  font-size: 0.78rem;
  font-weight: 600;
  color: var(--color-amber-dark);
}

.tap-hint {
  display: block;
  margin-top: 0.4rem;
  font-size: 0.72rem;
  font-weight: 600;
  color: var(--color-amber-dark);
}
</style>
