<script setup>
// A multi-day event opened from its card: a page of its own with the event's days as cards.
// Tapping a day opens that day (its details, and where the worker applies).
import { computed, onBeforeUnmount, onMounted } from 'vue'
import { eventDates } from '@/utils/eventGroups'
import DayCard from '@/components/DayCard.vue'

const props = defineProps({
  group: { type: Object, required: true }, // the event, from groupByEvent()
  days: { type: Array, required: true }, // its days, from splitByDay()
  mode: { type: String, default: 'available' },
  busyKey: { type: String, default: null },
  error: { type: String, default: '' },
  filterLabel: { type: String, default: '' }, // the filter the list is under, when it is not "All jobs"
})
const emit = defineEmits(['close', 'open-day', 'confirm', 'confirm-all', 'interest-all', 'withdraw', 'cancel'])

function onKey(event) {
  if (event.key === 'Escape') emit('close')
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))

// Days waiting for the worker's answer (mine) — confirm them all in one tap.
const awaiting = computed(() =>
  props.mode === 'mine' ? props.group.entries.filter((i) => i.kind === 'assignment' && i.status !== 'confirmed') : [],
)

// Apply for every day in one tap — only when each day has a single plain shift (nothing to choose).
const plainAll = computed(() =>
  props.mode === 'available' && props.days.length > 1 && props.days.every((d) => d.entries.length === 1 && !d.entries[0].positions?.length)
    ? props.days.map((d) => d.entries[0])
    : [],
)

const allKey = computed(() => `all-${props.group.eventId}`)
const confirmAllKey = computed(() => `confirm-all-${props.group.key}`)
</script>

<template>
  <div class="page" role="dialog" aria-modal="true" :aria-label="group.title">
    <header class="bar">
      <button type="button" class="back" @click="emit('close')">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
          <path d="M15 5l-7 7 7 7" stroke-linecap="round" stroke-linejoin="round" />
        </svg>
        Back
      </button>
      <h2 class="title">{{ group.title }}</h2>
      <p class="dates">{{ eventDates(group) }}</p>
      <p v-if="filterLabel" class="filter-chip">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 7h16M7 12h10M10 17h4" stroke-linecap="round" /></svg>
        {{ filterLabel }}
      </p>
    </header>

    <div class="body">
      <p v-if="error" class="error" role="alert">{{ error }}</p>

      <button
        v-if="awaiting.length > 1"
        type="button"
        class="all-button all-button--confirm"
        :disabled="busyKey === confirmAllKey"
        @click="emit('confirm-all', awaiting, group.key)"
      >
        {{ busyKey === confirmAllKey ? 'Confirming…' : `Confirm all ${awaiting.length} days` }}
      </button>

      <button
        v-if="plainAll.length > 1"
        type="button"
        class="all-button"
        :disabled="busyKey === allKey"
        @click="emit('interest-all', plainAll, group.eventId)"
      >
        {{ busyKey === allKey ? 'Applying…' : `Express interest in all ${plainAll.length} days` }}
      </button>

      <div class="days">
        <DayCard
          v-for="day in days"
          :key="day.key"
          :day="day"
          :mode="mode"
          :busy-key="busyKey"
          @open="emit('open-day', $event)"
          @confirm="(items, key) => emit('confirm', items, key)"
          @withdraw="(items, key) => emit('withdraw', items, key)"
          @cancel="emit('cancel', $event)"
        />
      </div>
    </div>
  </div>
</template>

<style scoped>
.page {
  position: fixed;
  inset: 0;
  z-index: 25; /* above the tab bar and the list, below the sheets (30) a day opens in */
  display: flex;
  flex-direction: column;
  overflow-y: auto;
  background: var(--color-paper);
}

.bar {
  position: sticky;
  top: 0;
  z-index: 2;
  padding: calc(0.8rem + env(safe-area-inset-top)) 1.25rem 0.9rem;
  background: var(--color-paper);
  border-bottom: 1px solid var(--color-line);
}

.back {
  display: inline-flex;
  align-items: center;
  gap: 0.25rem;
  margin: 0 0 0.5rem -0.3rem;
  padding: 0.2rem 0.3rem;
  border: none;
  background: none;
  font: inherit;
  font-size: 1rem;
  font-weight: 600;
  color: var(--color-slate);
  cursor: pointer;
}

.back svg {
  width: 1.2rem;
  height: 1.2rem;
}

.title {
  margin: 0;
  font-family: var(--font-display);
  font-size: 1.4rem;
  font-weight: 700;
  color: var(--color-ink);
}

.dates {
  margin: 0.15rem 0 0;
  font-size: 1rem;
  color: var(--color-slate);
}

.filter-chip {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  margin: 0.5rem 0 0;
  padding: 0.2rem 0.65rem;
  border-radius: 999px;
  background: rgba(224, 151, 58, 0.18);
  font-size: 0.78rem;
  font-weight: 700;
  color: var(--color-amber-dark);
}

.filter-chip svg {
  width: 0.95rem;
  height: 0.95rem;
}

.body {
  padding: 1rem 1.25rem calc(1.5rem + env(safe-area-inset-bottom));
}

.error {
  margin: 0 0 0.9rem;
  color: var(--color-danger);
  background: rgba(181, 83, 63, 0.08);
  border: 1px solid rgba(181, 83, 63, 0.25);
  border-radius: 8px;
  padding: 0.6rem 0.8rem;
  font-size: 0.85rem;
}

.all-button {
  width: 100%;
  margin: 0 0 0.75rem;
  padding: 0.7rem;
  border: none;
  border-radius: 10px;
  background: var(--color-amber);
  color: var(--color-ink);
  font: inherit;
  font-size: 0.9rem;
  font-weight: 700;
  cursor: pointer;
}

.all-button--confirm {
  background: var(--color-green);
  color: #fff;
}

.all-button:disabled {
  opacity: 0.6;
  cursor: default;
}

.days {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}
</style>
