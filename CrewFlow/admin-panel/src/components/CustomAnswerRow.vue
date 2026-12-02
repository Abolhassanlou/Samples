<script setup>
// One question and a worker's answer on the admin's worker page. Read-only for a
// question the worker answers themselves; for an internal one (not shown to the
// worker) there is an Edit, because the company is the one who fills it in.
import { ref, computed } from 'vue'
import { saveWorkerAnswers } from '@/api/customFields'
import { verifyWorkerQualification } from '@/api/workers'
import { formatAnswer, isAnswered, validityFor, formatDay, answerFor } from '@/utils/customAnswers'

const props = defineProps({
  field: { type: Object, required: true }, // CustomFieldDefinition
  answers: { type: Array, required: true }, // all of the worker's answers
  userId: { type: [String, Number], required: true },
  // The worker's qualifications — a Skills answer is also their claim to the qualification of the
  // same name, which may wait here for the admin's confirmation before it counts for shifts.
  qualifications: { type: Array, default: () => [] },
})

const emit = defineEmits(['updated', 'verified'])

const claim = computed(() => props.qualifications.find((q) => q.custom_field_definition_id === props.field.id) || null)
const waiting = computed(() => answered.value && !!claim.value && claim.value.awaiting_verification && !claim.value.is_expired)
const confirming = ref(false)
const confirmError = ref('')

async function confirmClaim() {
  confirming.value = true
  confirmError.value = ''
  try {
    await verifyWorkerQualification(props.userId, claim.value.id)
    emit('verified')
  } catch (e) {
    confirmError.value = e.response?.data?.message || 'Could not confirm. Try again.'
  } finally {
    confirming.value = false
  }
}

const internal = computed(() => props.field.visible_to_worker === false)
const answered = computed(() => isAnswered(props.field, props.answers))
const validity = computed(() => validityFor(props.field, props.answers))

const editing = ref(false)
const value = ref('')
const validUntil = ref('')
const saving = ref(false)
const error = ref('')

function startEdit() {
  const raw = answerFor(props.answers, props.field.id)
  if (props.field.field_type === 'multi_select') {
    try {
      value.value = raw ? JSON.parse(raw) : []
    } catch {
      value.value = []
    }
  } else if (props.field.field_type === 'boolean') {
    value.value = raw === 'true' ? 'true' : 'false'
  } else {
    value.value = raw ?? ''
  }
  validUntil.value = props.answers.find((a) => a.custom_field_definition_id === props.field.id)?.valid_until || ''
  error.value = ''
  editing.value = true
}

// Does the answer claim the thing the date belongs to? (Matches the server.)
function positive() {
  const f = props.field
  if (f.field_type === 'boolean') return value.value === 'true'
  if (f.field_type === 'multi_select') return Array.isArray(value.value) && value.value.length > 0
  return value.value !== null && String(value.value).trim() !== ''
}
const asksForDate = computed(() => !!props.field.has_expiry && positive())

function stored() {
  const f = props.field
  if (f.field_type === 'multi_select') return JSON.stringify(value.value || [])
  if (value.value === '' || value.value === null || value.value === undefined) return null
  return String(value.value)
}

async function save() {
  error.value = ''
  if (asksForDate.value && !validUntil.value) {
    error.value = 'Enter the date it is valid until.'
    return
  }

  saving.value = true
  try {
    const updated = await saveWorkerAnswers(props.userId, [
      {
        custom_field_definition_id: props.field.id,
        value: stored(),
        valid_until: asksForDate.value ? validUntil.value : null,
      },
    ])
    emit('updated', updated)
    editing.value = false
  } catch (e) {
    const fieldErrors = e.response?.data?.errors
    error.value =
      (fieldErrors && Object.values(fieldErrors).flat().join(' ')) ||
      e.response?.data?.message ||
      'Could not save this answer.'
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="skill-row" :class="{ 'skill-row--editing': editing }">
    <div class="row-main">
      <span class="skill-label">
        {{ field.label }}
        <span v-if="!field.is_active" class="question-disabled">disabled</span>
        <span v-if="internal" class="internal-tag" title="Not shown to the worker">Internal</span>
      </span>

      <span v-if="!editing" class="skill-value">
        <template v-if="answered">
          {{ formatAnswer(field, answers) }}
          <span v-if="validity" class="q-badge" :class="{ 'q-badge--expired': validity.expired }">
            {{ validity.expired ? 'Expired' : 'Valid until' }} {{ formatDay(validity.date) }}
          </span>
        </template>
        <span v-else-if="field.is_required" class="skill-value--missing">Required — not answered yet</span>
        <template v-else>—</template>
        <button v-if="internal" class="edit-link" @click="startEdit">Edit</button>
        <template v-if="waiting">
          <span class="q-badge q-badge--wait" title="This skill needs your confirmation before it counts for shifts">Waiting for your confirmation</span>
          <button class="edit-link" :disabled="confirming" @click="confirmClaim">{{ confirming ? 'Confirming…' : 'Confirm' }}</button>
        </template>
      </span>
      <p v-if="confirmError" class="ed-error" role="alert">{{ confirmError }}</p>
    </div>

    <div v-if="editing" class="editor">
      <input v-if="field.field_type === 'text'" v-model="value" type="text" class="ed-input" />
      <input v-else-if="field.field_type === 'number'" v-model="value" type="number" class="ed-input" />
      <input v-else-if="field.field_type === 'date'" v-model="value" type="date" class="ed-input" />
      <select v-else-if="field.field_type === 'select'" v-model="value" class="ed-input">
        <option value="">—</option>
        <option v-for="opt in field.options || []" :key="opt" :value="opt">{{ opt }}</option>
      </select>
      <div v-else-if="field.field_type === 'multi_select'" class="ed-multi">
        <label v-for="opt in field.options || []" :key="opt" class="ed-multi-option">
          <input v-model="value" type="checkbox" :value="opt" />
          {{ opt }}
        </label>
      </div>
      <label v-else-if="field.field_type === 'boolean'" class="ed-multi-option">
        <input type="checkbox" :checked="value === 'true'" @change="value = $event.target.checked ? 'true' : 'false'" />
        Yes
      </label>

      <label v-if="asksForDate" class="ed-date">
        Valid until
        <input v-model="validUntil" type="date" class="ed-input" />
      </label>

      <span class="ed-actions">
        <button class="edit-link" :disabled="saving" @click="save">{{ saving ? 'Saving…' : 'Save' }}</button>
        <button class="edit-link edit-link--quiet" :disabled="saving" @click="editing = false">Cancel</button>
      </span>
      <p v-if="error" class="ed-error" role="alert">{{ error }}</p>
    </div>
  </div>
</template>

<style scoped>
.skill-row {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  padding: 0.7rem 0;
  border-bottom: 1px solid var(--color-line);
}

.skill-row:last-child {
  border-bottom: none;
}

.row-main {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 1rem;
}

.skill-label {
  font-size: 0.85rem;
  font-weight: 600;
}

.skill-value {
  font-size: 0.85rem;
  color: var(--color-slate);
}

.skill-value--missing {
  color: var(--color-amber-dark);
  font-weight: 600;
}

/* A question since switched off, still listed because this worker had answered it. */
.question-disabled {
  margin-left: 0.5rem;
  font-size: 0.68rem;
  font-weight: 600;
  color: var(--color-slate);
  background: var(--color-paper);
  border: 1px solid var(--color-line);
  border-radius: 999px;
  padding: 0.05rem 0.5rem;
}

.internal-tag {
  margin-left: 0.5rem;
  font-size: 0.68rem;
  font-weight: 600;
  color: var(--color-danger);
  background: rgba(181, 83, 63, 0.1);
  border-radius: 999px;
  padding: 0.05rem 0.5rem;
}

.q-badge {
  margin-left: 0.5rem;
  font-size: 0.72rem;
  font-weight: 600;
  padding: 0.12rem 0.5rem;
  border-radius: 999px;
  background: rgba(76, 139, 108, 0.14);
  color: var(--color-green);
}

.q-badge--wait {
  background: rgba(214, 158, 46, 0.16);
  color: var(--color-amber-dark);
}

.q-badge--expired {
  background: rgba(181, 83, 63, 0.12);
  color: var(--color-danger);
}

.edit-link {
  background: none;
  border: none;
  padding: 0;
  margin-left: 0.8rem;
  color: var(--color-amber-dark);
  font-size: 0.82rem;
  font-weight: 600;
  cursor: pointer;
}

.edit-link--quiet {
  color: var(--color-slate);
}

.editor {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.6rem;
}

.ed-input {
  padding: 0.4rem 0.55rem;
  border: 1px solid var(--color-line);
  border-radius: 6px;
  font: inherit;
  font-size: 0.88rem;
  background: #fff;
}

.ed-multi {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem 1rem;
}

.ed-multi-option {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  font-size: 0.85rem;
}

.ed-date {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  font-size: 0.82rem;
}

.ed-actions {
  margin-left: auto;
}

.ed-error {
  flex-basis: 100%;
  margin: 0;
  color: var(--color-danger);
  font-size: 0.82rem;
}
</style>
