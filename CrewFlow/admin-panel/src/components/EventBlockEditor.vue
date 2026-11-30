<script setup>
// The hours of an event's days: one list of groups for every day, and — by clicking a
// day — hours of its own for that day. A day can be taken out (×) and put back (↺).
// v-model is a block (see blankBlock in utils/eventDays).
import EventGroupsEditor from '@/components/EventGroupsEditor.vue'
import { withDays } from '@/utils/eventDays'

const props = defineProps({
  modelValue: { type: Object, required: true },
  qualifications: { type: Array, default: () => [] },
  rateType: { type: String, default: 'hourly' },
})
const emit = defineEmits(['update:modelValue'])

const patch = (changes) => emit('update:modelValue', { ...props.modelValue, ...changes })

const removedDays = () => props.modelValue.all.filter((d) => !props.modelValue.days.includes(d))

// Every day in date order — a day taken out keeps its place, just in another colour.
const tabDays = () => [...new Set([...props.modelValue.all, ...props.modelValue.days])].sort()

function removeDay(date) {
  emit('update:modelValue', withDays(props.modelValue, props.modelValue.days.filter((d) => d !== date)))
}

function restoreDay(date) {
  const block = props.modelValue
  emit('update:modelValue', withDays(block, block.all.filter((d) => d === date || block.days.includes(d))))
}

// Which hours the editor shows: '' = the shared ones, or one day's own.
const openDay = (date) => patch({ open: date })

// Changing a day's hours gives that day its own copy; the other days keep the shared ones.
function setDayGroups(date, groups) {
  patch({ overrides: { ...props.modelValue.overrides, [date]: groups } })
}

// This day's own description; empty = the event's.
function setNote(date, text) {
  const notes = { ...(props.modelValue.notes || {}) }
  if (text.trim()) notes[date] = text
  else delete notes[date]
  patch({ notes })
}

const isCustom = (date) => Boolean(props.modelValue.overrides[date] || props.modelValue.notes?.[date])

function resetDay(date) {
  const { [date]: _gone, ...rest } = props.modelValue.overrides
  patch({ overrides: rest })
}

function dayLabel(date) {
  const [y, m, d] = date.split('-').map(Number)
  return new Date(y, m - 1, d).toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' })
}

const showingShared = () => props.modelValue.open === '' || !props.modelValue.days.includes(props.modelValue.open)
</script>

<template>
  <div>
    <div v-if="modelValue.days.length > 1 || removedDays().length" class="day-tabs">
      <button type="button" class="day-tab day-tab--all" :class="{ 'day-tab--open': showingShared() }" @click="openDay('')">All days</button>
      <template v-for="date in tabDays()" :key="date">
        <span
          v-if="modelValue.days.includes(date)"
          class="day-tab"
          :class="{ 'day-tab--open': modelValue.open === date, 'day-tab--custom': isCustom(date) }"
        >
          <button type="button" class="day-tab-main" @click="openDay(date)">{{ dayLabel(date) }}<span v-if="isCustom(date)"> ✎</span></button>
          <button type="button" class="day-tab-x" :aria-label="`Remove ${date}`" @click="removeDay(date)">×</button>
        </span>
        <button v-else type="button" class="day-tab day-tab--all day-tab--removed" :title="'Click to put this day back'" @click="restoreDay(date)">
          ↺ {{ dayLabel(date) }}
        </button>
      </template>
    </div>

    <template v-if="showingShared()">
      <p v-if="modelValue.days.length > 1" class="day-note">These hours apply to every day — unless you change a day on its own.</p>
      <EventGroupsEditor
        :model-value="modelValue.groups"
        :qualifications="qualifications"
        :rate-type="rateType"
        :first-day="modelValue.days[0] || ''"
        :day-count="modelValue.days.length"
        @update:model-value="patch({ groups: $event })"
      />
    </template>
    <template v-else>
      <div class="day-panel-head">
        <strong>{{ dayLabel(modelValue.open) }} only</strong>
        <button v-if="modelValue.overrides[modelValue.open]" type="button" class="link-button" @click="resetDay(modelValue.open)">Same as the other days</button>
      </div>
      <label class="day-notes">
        <span class="notes-label">About this day <span class="notes-hint">— optional; empty uses the event's description</span></span>
        <textarea :value="modelValue.notes?.[modelValue.open] || ''" rows="8" class="notes-input" @input="setNote(modelValue.open, $event.target.value)"></textarea>
      </label>
      <EventGroupsEditor
        :model-value="modelValue.overrides[modelValue.open] || modelValue.groups"
        :qualifications="qualifications"
        :rate-type="rateType"
        :first-day="modelValue.open"
        @update:model-value="setDayGroups(modelValue.open, $event)"
      />
    </template>
  </div>
</template>

<style scoped>
.day-tabs {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
  margin-bottom: 0.8rem;
}

.day-tab {
  display: inline-flex;
  align-items: center;
  padding: 0;
  border: 1px solid var(--color-line);
  border-radius: 999px;
  background: #fff;
  font: inherit;
  font-size: 0.8rem;
  overflow: hidden;
}

.day-tab--all {
  padding: 0.25rem 0.75rem;
  cursor: pointer;
}

.day-tab-main,
.day-tab-x {
  border: 0;
  background: none;
  font: inherit;
  cursor: pointer;
}

.day-tab-main {
  padding: 0.25rem 0.3rem 0.25rem 0.75rem;
}

.day-tab-x {
  padding: 0.25rem 0.6rem 0.25rem 0.2rem;
  color: var(--color-slate);
}

.day-tab.day-tab--custom {
  border-color: var(--color-amber-dark);
  font-weight: 700;
}

.day-tab.day-tab--open {
  outline: 2px solid var(--color-ink);
  outline-offset: 1px;
}

.day-tab.day-tab--removed {
  border: 1px dashed #d98c82;
  background: #fdecea;
  color: #b4402f;
  text-decoration: line-through;
}

.day-note {
  margin: 0 0 0.7rem;
  font-size: 0.8rem;
  color: var(--color-slate);
}

.day-panel-head {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  margin-bottom: 0.7rem;
}

.day-notes {
  display: block;
  margin-bottom: 0.8rem;
}

.notes-label {
  display: block;
  margin-bottom: 0.35rem;
  font-size: 0.78rem;
  font-weight: 600;
  color: var(--color-slate);
}

.notes-hint {
  font-weight: 400;
}

.notes-input {
  min-height: 11rem;
  line-height: 1.5;
  resize: vertical;
  width: 100%;
  box-sizing: border-box;
  padding: 0.5rem 0.65rem;
  border: 1px solid var(--color-line);
  border-radius: 6px;
  font: inherit;
  font-size: 0.9rem;
  background: #fff;
}

.link-button {
  border: 0;
  background: none;
  font: inherit;
  font-size: 0.82rem;
  font-weight: 600;
  color: var(--color-slate);
  text-decoration: underline;
  cursor: pointer;
}
</style>
