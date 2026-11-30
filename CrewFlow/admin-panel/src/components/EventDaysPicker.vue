<script setup>
// The days of an event: when it starts and ends (every day in between is a day of work),
// optionally repeating weekly. The list that comes out can be trimmed day by day.
// v-model is the list of dates: ['YYYY-MM-DD', ...]. Times and headcount are the
// staff groups' business (EventGroupsEditor).
import { ref, watch } from 'vue'
import { blockDates, dayKey } from '@/utils/eventDays'

const props = defineProps({
  modelValue: { type: Array, required: true },
  // One day: just a date — no last day, no repeat.
  single: { type: Boolean, default: false },
  // Show the list of days as removable chips (the event form has its own, clickable list).
  chips: { type: Boolean, default: true },
  // Start from an existing range (editing an event) instead of empty fields.
  initialFrom: { type: String, default: '' },
  initialTo: { type: String, default: '' },
  repeatable: { type: Boolean, default: true },
  // A new event can't start in the past; an existing one may already have.
  minToday: { type: Boolean, default: true },
})
// `pattern` carries every day the dates describe, including ones removed by hand since.
const emit = defineEmits(['update:modelValue', 'pattern'])

const from = ref(props.initialFrom)
const to = ref(props.initialTo || props.initialFrom)
const repeat = ref('none') // none | weekly
const repeatUntil = ref('')
const endDayEdited = ref(Boolean(props.initialTo))

const today = props.minToday ? dayKey(new Date()) : ''

// The last day follows the first until it is set on purpose.
watch(from, (value) => {
  if (props.single || !endDayEdited.value || !to.value || to.value < value) to.value = value
})

// Any change to the pattern rebuilds the list (days removed by hand come back then).
watch([from, to, repeat, repeatUntil], () => {
  const list = blockDates({
    from: from.value,
    to: props.single ? '' : to.value,
    repeatUntil: !props.single && repeat.value === 'weekly' ? repeatUntil.value : '',
  })
  emit('pattern', list)
  emit('update:modelValue', list)
})

function remove(date) {
  emit('update:modelValue', props.modelValue.filter((d) => d !== date))
}

function label(dateKey) {
  const [y, m, d] = dateKey.split('-').map(Number)
  return new Date(y, m - 1, d).toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' })
}
</script>

<template>
  <div class="days-picker">
    <div class="pattern-grid">
      <label class="field">
        <span class="field-label">{{ single ? 'Date' : 'First day' }}</span>
        <input v-model="from" type="date" :min="today" class="field-input" required />
      </label>
      <template v-if="!single">
        <label class="field">
          <span class="field-label">Last day</span>
          <input v-model="to" type="date" :min="from || today" class="field-input" required @input="endDayEdited = true" />
        </label>
        <label v-if="repeatable" class="field">
          <span class="field-label">Repeat</span>
          <select v-model="repeat" class="field-input">
            <option value="none">Doesn't repeat</option>
            <option value="weekly">Every week</option>
          </select>
        </label>
        <label v-if="repeatable && repeat === 'weekly'" class="field">
          <span class="field-label">Until</span>
          <input v-model="repeatUntil" type="date" :min="to || from || today" class="field-input" required />
        </label>
      </template>
    </div>

    <div v-if="chips && modelValue.length > 1" class="chips" role="list">
      <span v-for="date in modelValue" :key="date" class="chip" role="listitem">
        {{ label(date) }}
        <button type="button" class="chip-x" :aria-label="`Remove ${date}`" @click="remove(date)">×</button>
      </span>
    </div>
  </div>
</template>

<style scoped>
.days-picker {
  display: flex;
  flex-direction: column;
  gap: 0.9rem;
}

.pattern-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
  gap: 1rem;
}

.field-label {
  display: block;
  font-size: 0.78rem;
  font-weight: 600;
  color: var(--color-slate);
  margin-bottom: 0.35rem;
}

.field-input {
  width: 100%;
  box-sizing: border-box;
  padding: 0.5rem 0.65rem;
  border: 1px solid var(--color-line);
  border-radius: 6px;
  font: inherit;
  font-size: 0.9rem;
  background: #fff;
}

.chips {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
}

.chip {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  padding: 0.2rem 0.3rem 0.2rem 0.7rem;
  font-size: 0.8rem;
  font-weight: 600;
  background: rgba(74, 90, 106, 0.1);
  color: var(--color-ink);
  border-radius: 999px;
}

.chip-x {
  width: 1.3rem;
  height: 1.3rem;
  padding: 0;
  line-height: 1;
  font-size: 1rem;
  border: none;
  border-radius: 50%;
  background: transparent;
  color: var(--color-slate);
  cursor: pointer;
}

.chip-x:hover {
  background: rgba(181, 83, 63, 0.18);
  color: var(--color-danger);
}
</style>
