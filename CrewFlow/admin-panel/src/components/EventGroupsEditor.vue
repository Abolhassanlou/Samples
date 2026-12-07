<script setup>
// The roles an event needs, each with its own hours: "Waiter 17:00–03:00 ×5",
// "Bartender 18:00–02:00 ×2". The role comes from the company's own list (Event settings) —
// or is made right here. Every day of the event gets one shift per group.
// v-model is the list of groups (see blankGroup in utils/eventDays).
import { ref, computed, onMounted } from 'vue'
import { addDays, blankGroup, daysBetween, endDays } from '@/utils/eventDays'
import { shiftRoles, loadShiftRoles, addShiftRole, roleError } from '@/utils/shiftRoles'
import { groupQualifications } from '@/utils/skillGroups'

const props = defineProps({
  modelValue: { type: Array, required: true },
  qualifications: { type: Array, default: () => [] },
  rateType: { type: String, default: 'hourly' },
  // The first chosen day — lets a group that runs past midnight say which day it ends on.
  firstDay: { type: String, default: '' },
  // How many days these groups repeat on; the end date then belongs to the first one.
  dayCount: { type: Number, default: 1 },
})
const emit = defineEmits(['update:modelValue'])

// One card per skill, its branches inside it.
const skillGroups = computed(() => groupQualifications(props.qualifications))

function update(index, patch) {
  emit('update:modelValue', props.modelValue.map((g, i) => (i === index ? { ...g, ...patch } : g)))
}

// The end copies the start until it has been typed by hand — usually only the hour changes.
function setStart(index, value) {
  const g = props.modelValue[index]
  update(index, g.endEdited ? { start: value } : { start: value, end: value })
}

function toggleQualification(index, id) {
  const g = props.modelValue[index]
  const has = g.qualification_ids.includes(id)
  update(index, { qualification_ids: has ? g.qualification_ids.filter((q) => q !== id) : [...g.qualification_ids, id] })
}

// The end date: the event day by default, the next day when the end time is not after
// the start (21:00 → 03:00). Picking a date by hand overrides that. For events of several
// days it is the end of the first day; every other day ends the same number of days later.
function endDate(g) {
  return props.firstDay ? addDays(props.firstDay, endDays(g)) : ''
}

function setEndDate(index, value) {
  if (!value || !props.firstDay) return
  update(index, { endOffset: daysBetween(props.firstDay, value), endEdited: true })
}

function add() {
  const last = props.modelValue[props.modelValue.length - 1]
  emit('update:modelValue', [...props.modelValue, blankGroup({ quantity: last?.quantity || 1 })])
}

onMounted(() => loadShiftRoles())

// Role picker. A group is either "for a role" (roleId set, its name is the role's name),
// or still carries an older free-typed name ("custom"), or has neither.
const NEW = '__new'
const CUSTOM = '__custom'
const makingRoleFor = ref(null) // key of the group whose "new role" field is open
const newRoleName = ref('')
const roleMessage = ref('')
const savingRole = ref(false)

const selectValue = (g) => (g.roleId ? String(g.roleId) : g.name.trim() ? CUSTOM : '')

function pickRole(index, value) {
  const g = props.modelValue[index]
  roleMessage.value = ''
  if (value === NEW) {
    makingRoleFor.value = g.key
    newRoleName.value = ''
    return
  }
  makingRoleFor.value = null
  if (value === CUSTOM) return
  if (!value) {
    update(index, { roleId: null, name: '' })
    return
  }
  const role = shiftRoles.value.find((r) => r.id === Number(value))
  if (role) update(index, { roleId: role.id, name: role.name })
}

async function saveNewRole(index) {
  const name = newRoleName.value.trim()
  if (!name || savingRole.value) return
  savingRole.value = true
  roleMessage.value = ''
  try {
    const role = await addShiftRole(name)
    update(index, { roleId: role.id, name: role.name })
    makingRoleFor.value = null
    newRoleName.value = ''
  } catch (error) {
    roleMessage.value = roleError(error)
  } finally {
    savingRole.value = false
  }
}

// Nothing to choose from yet: ask for the first role straight away instead of an empty list.
const asksForRole = (g) => makingRoleFor.value === g.key || (!shiftRoles.value.length && !g.roleId && !g.name.trim())

function remove(index) {
  emit('update:modelValue', props.modelValue.filter((_, i) => i !== index))
}
</script>

<template>
  <div class="groups">
    <div v-for="(g, i) in modelValue" :key="g.key" class="group">
      <div class="group-grid">
        <div class="field group-name">
          <label class="field-label" :for="`role-${g.key}`">Role</label>
          <div v-if="asksForRole(g)" class="new-role">
            <input
              :id="`role-${g.key}`"
              v-model="newRoleName"
              type="text"
              class="field-input"
              maxlength="255"
              :placeholder="shiftRoles.length ? 'Name of the new role' : 'Your first role, e.g. Waiter'"
              @keydown.enter.prevent="saveNewRole(i)"
            />
            <button type="button" class="role-save" :disabled="!newRoleName.trim() || savingRole" @click="saveNewRole(i)">Save role</button>
            <button v-if="shiftRoles.length" type="button" class="role-cancel" @click="makingRoleFor = null">Cancel</button>
          </div>
          <select v-else :id="`role-${g.key}`" class="field-input" :value="selectValue(g)" @change="pickRole(i, $event.target.value)">
            <option value="">— No role —</option>
            <option v-for="r in shiftRoles" :key="r.id" :value="String(r.id)">{{ r.name }}</option>
            <option v-if="selectValue(g) === CUSTOM" :value="CUSTOM">{{ g.name.trim() }} (custom name)</option>
            <option :value="NEW">+ New role…</option>
          </select>
          <p v-if="roleMessage && asksForRole(g)" class="role-error" role="alert">{{ roleMessage }}</p>
        </div>
        <label class="field">
          <span class="field-label">Starts</span>
          <input :value="g.start" type="time" class="field-input" required @input="setStart(i, $event.target.value)" />
        </label>
        <label class="field">
          <span class="field-label">Ends</span>
          <input :value="g.end" type="time" class="field-input" required @input="update(i, { end: $event.target.value, endEdited: true })" @change="update(i, { end: $event.target.value, endEdited: true })" />
        </label>
        <label class="field">
          <span class="field-label">{{ dayCount > 1 ? 'End date (first day)' : 'End date' }}</span>
          <input :value="endDate(g)" type="date" class="field-input" :min="firstDay" :disabled="!firstDay" @change="setEndDate(i, $event.target.value)" />
          <!-- A role that lasts days is almost always a mistyped date (a month, a year). -->
          <span v-if="endDays(g) > 1" class="end-warning">⚠ Ends {{ endDays(g) }} days after it starts — is this date right?</span>
        </label>
        <label class="field">
          <span class="field-label">People</span>
          <input :value="g.quantity" type="number" min="1" class="field-input" required @input="update(i, { quantity: Number($event.target.value) || 1 })" />
        </label>
        <label class="field">
          <span class="field-label">{{ rateType === 'hourly' ? '€ per hour' : '€ per shift' }}</span>
          <input :value="g.rate" type="number" min="0" step="0.01" class="field-input" @input="update(i, { rate: $event.target.value })" />
        </label>
      </div>

      <div v-if="qualifications.length" class="requirements">
        <span class="field-label">Required skills <span class="hint">(none = anyone · tick a branch to ask for just that part of a skill)</span></span>
        <div class="skill-cards">
          <div v-for="skill in skillGroups" :key="skill.id" class="skill-card">
            <label class="requirement-option requirement-option--skill">
              <input type="checkbox" :checked="g.qualification_ids.includes(skill.id)" @change="toggleQualification(i, skill.id)" />
              {{ skill.label }}
            </label>
            <div v-if="skill.branches.length" class="skill-branches">
              <label v-for="b in skill.branches" :key="b.id" class="requirement-option">
                <input type="checkbox" :checked="g.qualification_ids.includes(b.id)" @change="toggleQualification(i, b.id)" />
                {{ b.label }}
              </label>
            </div>
          </div>
        </div>
      </div>

      <button v-if="modelValue.length > 1" type="button" class="link-danger" @click="remove(i)">Remove group</button>
    </div>

    <button type="button" class="add-group" @click="add">+ Another role, other hours</button>
  </div>
</template>

<style scoped>
.groups {
  display: flex;
  flex-direction: column;
  gap: 0.8rem;
}

.group {
  border: 1px solid var(--color-line);
  border-radius: 8px;
  padding: 1rem;
  background: #fff;
  display: flex;
  flex-direction: column;
  gap: 0.8rem;
}

.group-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(130px, 1fr));
  gap: 1rem;
}

.group-grid .group-name {
  grid-column: 1 / -1;
}

.new-role {
  display: flex;
  gap: 0.5rem;
  align-items: center;
}

.role-save {
  flex-shrink: 0;
  padding: 0.5rem 0.9rem;
  background: var(--color-amber);
  border: 1px solid var(--color-amber);
  border-radius: 6px;
  font: inherit;
  font-size: 0.85rem;
  font-weight: 600;
  color: var(--color-ink);
  cursor: pointer;
}

.role-save:disabled {
  opacity: 0.55;
  cursor: default;
}

.role-cancel {
  flex-shrink: 0;
  padding: 0.5rem 0.4rem;
  background: none;
  border: none;
  font: inherit;
  font-size: 0.85rem;
  color: var(--color-slate);
  cursor: pointer;
}

.role-error {
  margin: 0.3rem 0 0;
  font-size: 0.8rem;
  color: var(--color-danger);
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

.hint {
  font-weight: 400;
}

.requirements {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.requirements .field-label {
  margin: 0;
}

.skill-cards {
  display: flex;
  flex-wrap: wrap;
  gap: 0.6rem;
}

.skill-card {
  min-width: 9rem;
  padding: 0.5rem 0.75rem;
  background: var(--color-paper);
  border: 1px solid var(--color-line);
  border-radius: 8px;
}

.skill-branches {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  margin: 0.4rem 0 0 0.35rem;
  padding-left: 0.7rem;
  border-left: 2px solid var(--color-line);
}

.requirement-option {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  font-size: 0.85rem;
}

.requirement-option--skill {
  font-weight: 700;
}

.link-danger {
  align-self: flex-start;
  background: none;
  border: none;
  padding: 0;
  font: inherit;
  font-size: 0.82rem;
  font-weight: 600;
  color: var(--color-danger);
  cursor: pointer;
}

.add-group {
  align-self: flex-start;
  padding: 0.45rem 0.9rem;
  font: inherit;
  font-size: 0.85rem;
  font-weight: 600;
  color: var(--color-ink);
  background: #fff;
  border: 1px dashed var(--color-slate);
  border-radius: 8px;
  cursor: pointer;
}
.end-warning {
  font-size: 0.78rem;
  font-weight: 600;
  color: var(--color-amber-dark);
}
</style>
