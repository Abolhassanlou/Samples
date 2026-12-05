<script setup>
// The "where" of an event: the kind of place the company allows (Event settings → Location) and
// what that kind needs — an address, a meeting point with its time, or an online link.
// v-model is the form object itself (see utils/eventPlace.js for its place fields).
import { computed } from 'vue'
import { PLACE_KINDS } from '@/utils/eventPlace'
import MapPreview from '@/components/MapPreview.vue'

const props = defineProps({
  modelValue: { type: Object, required: true },
  enabledTypes: { type: Array, default: () => ['on_site', 'meeting_point', 'online'] },
  requireAddress: { type: Boolean, default: true },
})
const emit = defineEmits(['update:modelValue'])

const set = (key, value) => emit('update:modelValue', { ...props.modelValue, [key]: value })

// A kind the company switched off later still shows while an event uses it.
const kinds = computed(() => {
  const list = [...props.enabledTypes]
  if (!list.includes(props.modelValue.location_type)) list.push(props.modelValue.location_type)
  return list
})
const type = computed(() => props.modelValue.location_type || 'on_site')
</script>

<template>
  <div class="place">
    <label v-if="kinds.length > 1" class="field">
      <span class="field-label">Where does it happen?</span>
      <select class="field-input" :value="type" @change="set('location_type', $event.target.value)">
        <option v-for="k in kinds" :key="k" :value="k">{{ PLACE_KINDS[k]?.label || k }}</option>
      </select>
    </label>

    <label v-if="type !== 'online'" class="field">
      <span class="field-label">
        {{ type === 'meeting_point' ? 'Address of the event' : 'Address' }}
        <span v-if="!requireAddress" class="optional">(optional)</span>
      </span>
      <input :value="modelValue.location_address" type="text" class="field-input" maxlength="255" @input="set('location_address', $event.target.value)" />
      <MapPreview :address="modelValue.location_address" label="the address" />
    </label>

    <template v-if="type === 'meeting_point'">
      <div class="box">
        <label class="field">
          <span class="field-label">Meeting address — where everybody meets first</span>
          <input :value="modelValue.meeting_address" type="text" class="field-input" maxlength="255" @input="set('meeting_address', $event.target.value)" />
          <MapPreview :address="modelValue.meeting_address" label="the meeting point" />
        </label>

        <div class="when">
          <label class="field">
            <span class="field-label">Meeting time</span>
            <select class="field-input" :value="modelValue.meeting_mode" @change="set('meeting_mode', $event.target.value)">
              <option value="before">Minutes before the start</option>
              <option value="at">An exact time</option>
            </select>
          </label>

          <label v-if="modelValue.meeting_mode !== 'at'" class="field">
            <span class="field-label">Minutes before the start</span>
            <input :value="modelValue.meeting_minutes_before" type="number" min="0" max="1440" step="5" class="field-input" @input="set('meeting_minutes_before', $event.target.value)" />
          </label>
          <label v-else class="field">
            <span class="field-label">Time (every day)</span>
            <input :value="modelValue.meeting_time" type="time" class="field-input" @input="set('meeting_time', $event.target.value)" />
          </label>
        </div>
        <p class="hint">
          {{
            modelValue.meeting_mode === 'at'
              ? 'The workers meet at this time on every day of the event.'
              : 'For each day the meeting time is worked out from that day’s start, and follows it if the start is changed.'
          }}
        </p>
      </div>
    </template>

    <template v-if="type === 'online'">
      <div class="box">
        <label class="field">
          <span class="field-label">Link to the online event</span>
          <input :value="modelValue.online_link" type="url" class="field-input" maxlength="500" placeholder="https://…" @input="set('online_link', $event.target.value)" />
        </label>
        <label class="field">
          <span class="field-label">Instructions (room password, how to join …) <span class="optional">(optional)</span></span>
          <textarea :value="modelValue.online_instructions" rows="3" class="field-input" maxlength="2000" @input="set('online_instructions', $event.target.value)"></textarea>
        </label>
        <p class="hint">Only the workers you confirmed see the link — people who just applied do not.</p>
      </div>
    </template>
  </div>
</template>

<style scoped>
.place {
  display: flex;
  flex-direction: column;
  gap: 1rem;
}

.field {
  display: block;
}

.field-label {
  display: block;
  font-size: 0.78rem;
  font-weight: 600;
  color: var(--color-slate);
  margin-bottom: 0.35rem;
}

.optional {
  font-weight: 400;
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

.box {
  display: flex;
  flex-direction: column;
  gap: 0.9rem;
  padding: 0.9rem 1rem;
  background: var(--color-paper);
  border: 1px solid var(--color-line);
  border-radius: 8px;
}

.when {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
  gap: 1rem;
}

.hint {
  margin: 0;
  font-size: 0.82rem;
  color: var(--color-slate);
}
</style>
