<script setup>
// The worker's own days of one event, in the Jobs list — every day on its own row with its
// own status, so nothing is hidden behind a tap. A day waiting for the worker's answer has a
// Confirm button right on it; tapping the rest of the row opens that day's details.
import { computed } from 'vue'
import { eventDates, formatDayHeading, formatTime, groupName } from '@/utils/eventGroups'

const props = defineProps({
  group: { type: Object, required: true }, // from groupByEvent(): entries are assignments / interests
  busyKey: { type: String, default: null },
})
const emit = defineEmits(['open-item', 'confirm', 'confirm-all'])

function stateOf(item) {
  if (item.kind === 'assignment') {
    return item.status === 'confirmed'
      ? { text: 'Confirmed', cls: 'state--confirmed' }
      : { text: 'Please confirm', cls: 'state--pending' }
  }
  return item.status === 'waitlisted' ? { text: 'Waitlisted', cls: 'state--waiting' } : { text: 'Applied', cls: 'state--waiting' }
}

const rows = computed(() =>
  props.group.entries.map((item) => ({
    item,
    day: formatDayHeading(item.shift.starts_at),
    time: `${formatTime(item.shift.starts_at)} – ${formatTime(item.shift.ends_at)}`,
    name: groupName(item.shift, props.group.title),
    state: stateOf(item),
    needsConfirm: item.kind === 'assignment' && item.status !== 'confirmed',
  })),
)

const awaiting = computed(() => rows.value.filter((r) => r.needsConfirm).map((r) => r.item))
</script>

<template>
  <section class="block">
    <header class="head">
      <div class="head-text">
        <h3 class="title">{{ group.title }}</h3>
        <p class="dates">📅 {{ eventDates(group) }}</p>
        <p v-if="group.location" class="where">📍 {{ group.location }}</p>
      </div>
      <button
        v-if="awaiting.length > 1"
        type="button"
        class="confirm confirm--all"
        :disabled="busyKey === `confirm-all-${group.eventId}`"
        @click="emit('confirm-all', awaiting, group.eventId)"
      >
        {{ busyKey === `confirm-all-${group.eventId}` ? 'Confirming…' : `Confirm all ${awaiting.length} days` }}
      </button>
    </header>

    <ul class="days">
      <li v-for="row in rows" :key="`${row.item.kind}-${row.item.id}`" class="day" :class="{ 'day--changed': row.item.change_note }">
        <button type="button" class="day-main" @click="emit('open-item', row.item)">
          <span class="day-top">
            <span class="day-date">{{ row.day }}</span>
            <span class="state" :class="row.state.cls">{{ row.state.text }}</span>
          </span>
          <span class="day-time">{{ row.time }}<template v-if="row.name"> · {{ row.name }}</template><template v-if="row.item.role_name"> · {{ row.item.role_name }}</template></span>
          <span v-if="row.item.change_note" class="day-changed">⚠ Updated — {{ row.item.change_note }}</span>
        </button>
        <button
          v-if="row.needsConfirm"
          type="button"
          class="confirm"
          :disabled="busyKey === `confirm-${row.item.id}`"
          @click="emit('confirm', row.item)"
        >
          {{ busyKey === `confirm-${row.item.id}` ? '…' : 'Confirm' }}
        </button>
      </li>
    </ul>
  </section>
</template>

<style scoped>
.block {
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 12px;
  padding: 0.9rem 1rem 0.6rem;
}

.head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 0.8rem;
  margin-bottom: 0.5rem;
}

.title {
  margin: 0 0 0.3rem;
  font-family: var(--font-display);
  font-size: 1rem;
  font-weight: 700;
  color: var(--color-ink);
}

.dates,
.where {
  margin: 0.1rem 0;
  font-size: 0.8rem;
  color: var(--color-slate);
}

.days {
  list-style: none;
  margin: 0;
  padding: 0;
}

.day {
  display: flex;
  align-items: center;
  gap: 0.6rem;
  border-top: 1px solid var(--color-line);
}

.day--changed {
  background: rgba(224, 151, 58, 0.08);
}

.day-main {
  flex: 1;
  min-width: 0;
  display: block;
  padding: 0.7rem 0;
  background: none;
  border: none;
  font: inherit;
  text-align: left;
  cursor: pointer;
}

.day-top {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  flex-wrap: wrap;
}

.day-date {
  font-size: 0.95rem;
  font-weight: 700;
  color: var(--color-ink);
}

.day-time {
  display: block;
  margin-top: 0.15rem;
  font-size: 0.85rem;
  color: var(--color-slate);
}

.day-changed {
  display: block;
  margin-top: 0.3rem;
  font-size: 0.78rem;
  font-weight: 600;
  color: var(--color-amber-dark);
}

.state {
  font-size: 0.7rem;
  font-weight: 600;
  padding: 0.12rem 0.5rem;
  border-radius: 999px;
  white-space: nowrap;
  background: rgba(74, 90, 106, 0.12);
  color: var(--color-slate);
}

.state--confirmed {
  background: rgba(76, 139, 108, 0.15);
  color: var(--color-green);
}

.state--pending {
  background: rgba(224, 151, 58, 0.18);
  color: var(--color-amber-dark);
}

.confirm {
  flex-shrink: 0;
  padding: 0.5rem 0.9rem;
  border: 1px solid var(--color-green);
  border-radius: 8px;
  background: var(--color-green);
  color: #fff;
  font: inherit;
  font-size: 0.85rem;
  font-weight: 700;
  cursor: pointer;
}

.confirm:disabled {
  opacity: 0.6;
  cursor: default;
}

.confirm--all {
  padding: 0.45rem 0.8rem;
  font-size: 0.8rem;
}
</style>
