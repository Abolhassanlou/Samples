<script setup>
// Event settings — what a company defines once and then reuses in every event.
// Skills first: what workers can be asked for, each with its branches ("Mathematic" → "Algebra",
// "Geometry"). In an event you can require a whole skill or just one branch of it.
// Then the roles ("Waiter", "Bartender", "Driver" …): in an event you pick a role,
// say how many people you need and from when to when; each role has its own hours.
import { ref, reactive, computed, onMounted } from 'vue'
import AppShell from '@/components/layout/AppShell.vue'
import ConfirmDialog from '@/components/ConfirmDialog.vue'
import { askConfirm } from '@/utils/confirm'
import { fetchCompanySettings, updateCompanySettings } from '@/api/companySettings'
import { fetchCustomFields, createCustomField, updateCustomField, deleteCustomField } from '@/api/customFields'
import { shiftRoles, shiftRolesLoaded, loadShiftRoles, addShiftRole, renameShiftRole, removeShiftRole, roleError } from '@/utils/shiftRoles'

const loadError = ref('')
const error = ref('')
const busy = ref(false)

const newName = ref('')
const newDescription = ref('')

// A few common ones, one click each — so the first visit is not an empty page.
const SUGGESTIONS = ['Waiter', 'Bartender', 'Driver', 'Cook', 'Cleaner', 'Security']
const suggestions = computed(() => SUGGESTIONS.filter((s) => !shiftRoles.value.some((r) => r.name.toLowerCase() === s.toLowerCase())))

// ── Team chats: how long they live after the event ───────────────────────────
// Saved as company setting team_chat_retention_days: null = keep, 0 = when the event ends, N = N days after.
const RETENTION_CHOICES = [
  { value: 'forever', label: 'Keep forever' },
  { value: '0', label: 'Delete when the event ends' },
  { value: '10', label: 'Delete 10 days after the event' },
  { value: '20', label: 'Delete 20 days after the event' },
  { value: '30', label: 'Delete 30 days after the event' },
  { value: '90', label: 'Delete 90 days after the event' },
  { value: 'custom', label: 'Other number of days…' },
]
const retentionChoice = ref('forever')
const customDays = ref(14)
const retentionSaved = ref(false)
const retentionError = ref('')
const retentionLoaded = ref(false)

const retentionNote = computed(() => {
  if (retentionChoice.value === 'forever') return 'Team chats stay as long as the team exists.'
  const days = retentionChoice.value === 'custom' ? Number(customDays.value) || 0 : Number(retentionChoice.value)
  const when = days === 0 ? 'as soon as the event has ended' : `${days} day${days === 1 ? '' : 's'} after the event has ended`
  return `A team’s chat (messages included) is deleted ${when}. This runs every night — chats of events that ended longer ago than this go tonight. The teams themselves stay.`
})

function applyRetention(days) {
  if (days === null || days === undefined) {
    retentionChoice.value = 'forever'
    return
  }
  const preset = RETENTION_CHOICES.find((c) => c.value === String(days))
  if (preset) {
    retentionChoice.value = preset.value
  } else {
    retentionChoice.value = 'custom'
    customDays.value = days
  }
}

async function saveRetention() {
  retentionError.value = ''
  retentionSaved.value = false
  let days = null
  if (retentionChoice.value === 'custom') {
    days = Math.min(3650, Math.max(0, Math.floor(Number(customDays.value) || 0)))
    customDays.value = days
  } else if (retentionChoice.value !== 'forever') {
    days = Number(retentionChoice.value)
  }
  try {
    await updateCompanySettings({ team_chat_retention_days: days })
    retentionSaved.value = true
    setTimeout(() => { retentionSaved.value = false }, 2500)
  } catch (e) {
    retentionError.value = e?.response?.data?.message || 'Could not save. Check your connection and try again.'
  }
}

// ── Skills ───────────────────────────────────────────────────────────────────
// A skill is a Skills question of Worker settings (the worker answers it in their profile). A choice
// list's options are its branches. Expiry, "visible to the worker" and "needs your confirmation" stay in
// Worker settings → Skills.
const SKILL_TYPES = [
  { value: 'multi_select', label: 'With branches — worker can pick several' },
  { value: 'select', label: 'With branches — worker picks one' },
  { value: 'boolean', label: 'Plain skill — yes / no' },
]
const OTHER_TYPES = { text: 'Text', number: 'Number', date: 'Date' }

const skills = ref([])
const skillsLoaded = ref(false)
const skillError = ref('')
const skillBusy = ref(false)
const newSkillName = ref('')
const newSkillType = ref('multi_select')
const newSkillBranches = ref('')
const branchDrafts = reactive({})

const newHasBranches = computed(() => newSkillType.value !== 'boolean')
const hasBranches = (skill) => skill.field_type === 'select' || skill.field_type === 'multi_select'
const isSwitchable = (skill) => hasBranches(skill) || skill.field_type === 'boolean'

function skillMessage(e) {
  const fieldErrors = e?.response?.data?.errors
  if (fieldErrors) return Object.values(fieldErrors).flat().join(' ')
  return e?.response?.data?.message || 'Could not save. Check your connection and try again.'
}

async function loadSkills() {
  try {
    skills.value = await fetchCustomFields('skill')
    skillError.value = ''
  } catch {
    skillError.value = 'Could not load the skills. Check your connection and try again.'
  } finally {
    skillsLoaded.value = true
  }
}

function replaceSkill(updated) {
  skills.value = skills.value.map((s) => (s.id === updated.id ? updated : s))
}

function splitBranches(text) {
  const seen = new Set()
  return String(text || '')
    .split(',')
    .map((o) => o.trim())
    .filter((o) => {
      const k = o.toLowerCase()
      if (!o || seen.has(k)) return false
      seen.add(k)
      return true
    })
}

function slugify(label) {
  return label.trim().toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '') || 'skill'
}

async function addSkill() {
  const label = newSkillName.value.trim()
  if (!label || skillBusy.value) return
  skillBusy.value = true
  skillError.value = ''
  const base = {
    category: 'skill',
    label,
    field_type: newSkillType.value,
    options: newHasBranches.value ? splitBranches(newSkillBranches.value) : null,
    is_required: false,
    has_expiry: false,
    visible_to_worker: true,
    requires_verification: false,
  }
  try {
    try {
      await createCustomField({ ...base, key: slugify(label) })
    } catch (e) {
      // The key is taken (a deleted or similar question) — try again with a suffix.
      if (e?.response?.status !== 422) throw e
      await createCustomField({ ...base, key: `${slugify(label)}_${Date.now().toString(36).slice(-4)}` })
    }
    newSkillName.value = ''
    newSkillBranches.value = ''
    await loadSkills()
  } catch (e) {
    skillError.value = skillMessage(e)
  } finally {
    skillBusy.value = false
  }
}

async function patchSkill(skill, patch) {
  skillError.value = ''
  try {
    replaceSkill(await updateCustomField(skill.id, patch))
    return true
  } catch (e) {
    skillError.value = skillMessage(e)
    await loadSkills()
    return false
  }
}

async function renameSkill(skill, value) {
  const clean = String(value ?? '').trim()
  if (!clean || clean === skill.label) return
  await patchSkill(skill, { label: clean })
}

async function changeSkillType(skill, type) {
  if (type === skill.field_type) return
  if (type === 'boolean' && (skill.options || []).length) {
    const ok = await askConfirm({
      title: `Make “${skill.label}” a plain yes / no skill?`,
      message: 'Its branches are removed, and events that ask for one of them lose that requirement.',
      confirmLabel: 'Yes, remove the branches',
    })
    if (!ok) {
      await loadSkills() // puts the dropdown back
      return
    }
  }
  await patchSkill(skill, { field_type: type, options: type === 'boolean' ? null : skill.options || [] })
}

async function addBranches(skill) {
  const typed = splitBranches(branchDrafts[skill.id])
  if (!typed.length) return
  const have = new Set((skill.options || []).map((o) => o.toLowerCase()))
  const fresh = typed.filter((o) => !have.has(o.toLowerCase()))
  branchDrafts[skill.id] = ''
  if (!fresh.length) return
  await patchSkill(skill, { options: [...(skill.options || []), ...fresh] })
}

async function removeBranch(skill, option) {
  const ok = await askConfirm({
    title: `Remove the branch “${option}”?`,
    message: `Events that ask for “${skill.label}: ${option}” lose that requirement, and workers lose it as a recorded skill. Their answer in the profile is not touched.`,
    confirmLabel: 'Yes, remove it',
  })
  if (!ok) return
  await patchSkill(skill, { options: (skill.options || []).filter((o) => o !== option) })
}

async function removeSkill(skill) {
  const ok = await askConfirm({
    title: `Delete the skill “${skill.label}”?`,
    message: 'Every worker’s answer to it is deleted, and events that ask for it (or one of its branches) lose that requirement. This can’t be undone.',
    confirmLabel: 'Yes, delete the skill',
  })
  if (!ok) return
  skillError.value = ''
  try {
    await deleteCustomField(skill.id)
    skills.value = skills.value.filter((s) => s.id !== skill.id)
  } catch (e) {
    skillError.value = skillMessage(e)
  }
}

// ── Location: which kinds of place events can have ──────────────────────────
const LOCATION_KINDS = [
  { value: 'on_site', label: 'Address — the worker goes there by themselves', hint: 'Most events. One address; the workers find their own way.' },
  { value: 'meeting_point', label: 'Address + meeting point — everybody meets first', hint: 'The group meets at one place and time (not the start of the event), then goes to the address together.' },
  { value: 'online', label: 'Online — a link', hint: 'Teaching or meetings on a call. The workers you confirm see the link; applicants do not.' },
]
const locationTypes = ref(['on_site', 'meeting_point', 'online'])
const requireAddress = ref(true)
const locationLoaded = ref(false)
const locationSaved = ref(false)
const locationError = ref('')

function applyLocation(settings) {
  if (Array.isArray(settings.event_location_types) && settings.event_location_types.length) locationTypes.value = settings.event_location_types
  requireAddress.value = settings.event_requires_address !== false
}

async function saveLocation(changed) {
  locationError.value = ''
  locationSaved.value = false
  if (locationTypes.value.length === 0) {
    locationError.value = 'Keep at least one kind of place.'
    locationTypes.value = [changed]
  }
  try {
    await updateCompanySettings({ event_location_types: locationTypes.value, event_requires_address: requireAddress.value })
    locationSaved.value = true
    setTimeout(() => { locationSaved.value = false }, 2500)
  } catch (e) {
    locationError.value = e?.response?.data?.message || 'Could not save. Check your connection and try again.'
  }
}

onMounted(async () => {
  loadSkills()
  await loadShiftRoles(true)
  if (!shiftRolesLoaded.value) loadError.value = 'Could not load the roles. Check your connection and try again.'
  try {
    const settings = await fetchCompanySettings()
    applyRetention(settings.team_chat_retention_days)
    applyLocation(settings)
  } catch {
    retentionError.value = 'Could not load the chat setting.'
    locationError.value = 'Could not load the location setting.'
  } finally {
    retentionLoaded.value = true
    locationLoaded.value = true
  }
})

async function add(name = newName.value, description = newDescription.value) {
  const clean = name.trim()
  if (!clean || busy.value) return
  busy.value = true
  error.value = ''
  try {
    await addShiftRole(clean, description)
    if (name === newName.value) {
      newName.value = ''
      newDescription.value = ''
    }
  } catch (e) {
    error.value = roleError(e)
  } finally {
    busy.value = false
  }
}

// Name and description save as soon as the field is left.
async function save(role, field, value) {
  const clean = String(value ?? '').trim()
  if (field === 'name' && !clean) return // an empty name keeps the old one (the field resets on re-render)
  if ((role[field] ?? '') === clean) return
  error.value = ''
  try {
    await renameShiftRole(role.id, { name: field === 'name' ? clean : role.name, description: field === 'description' ? clean || null : role.description })
  } catch (e) {
    error.value = roleError(e)
    await loadShiftRoles(true)
  }
}

async function remove(role) {
  const used = role.shifts_count || 0
  const ok = await askConfirm({
    title: `Delete the role “${role.name}”?`,
    message: used
      ? `${used} shift${used === 1 ? ' uses' : 's use'} it. They keep their title and their workers — they just lose the link to this role. Events you create later can no longer pick it.`
      : 'No event uses it yet.',
    confirmLabel: 'Yes, delete the role',
  })
  if (!ok) return
  error.value = ''
  try {
    await removeShiftRole(role.id)
  } catch (e) {
    error.value = roleError(e)
  }
}
</script>

<template>
  <AppShell>
    <h1 class="page-title">Event settings</h1>
    <p class="page-lead">What you define once and reuse in every event.</p>

    <section class="panel">
      <h2 class="section-title">Skills</h2>
      <p class="section-lead">
        What you can ask workers for. Give a skill branches (for example <strong>Mathematic</strong> →
        Algebra, Geometry) and an event can require the whole skill or just one branch of it. Workers tick
        their branches in their profile under Skills.
      </p>

      <form class="add-row" @submit.prevent="addSkill">
        <input v-model="newSkillName" type="text" class="field-input add-name" maxlength="255" placeholder="New skill, e.g. Mathematic" aria-label="New skill name" />
        <select v-model="newSkillType" class="field-input" aria-label="Kind of skill">
          <option v-for="t in SKILL_TYPES" :key="t.value" :value="t.value">{{ t.label }}</option>
        </select>
        <input v-if="newHasBranches" v-model="newSkillBranches" type="text" class="field-input add-description" placeholder="Branches, separated by commas (optional)" aria-label="Branches" />
        <button type="submit" class="primary" :disabled="!newSkillName.trim() || skillBusy">Add skill</button>
      </form>

      <p v-if="skillError" class="error-line" role="alert">{{ skillError }}</p>

      <ul v-if="skills.length" class="skills">
        <li v-for="skill in skills" :key="skill.id" class="skill" :class="{ 'skill--off': !skill.is_active }">
          <div class="skill-head">
            <input class="role-name" type="text" :value="skill.label" maxlength="255" aria-label="Skill name" @change="renameSkill(skill, $event.target.value)" />
            <select v-if="isSwitchable(skill)" class="field-input skill-type" :value="skill.field_type" aria-label="Kind of skill" @change="changeSkillType(skill, $event.target.value)">
              <option v-for="t in SKILL_TYPES" :key="t.value" :value="t.value">{{ t.label }}</option>
            </select>
            <span v-else class="role-used">{{ OTHER_TYPES[skill.field_type] || skill.field_type }} answer — change it in Worker settings</span>
            <span v-if="!skill.is_active" class="off-badge">Switched off</span>
            <button type="button" class="delete" @click="removeSkill(skill)">Delete</button>
          </div>

          <div v-if="hasBranches(skill)" class="branches">
            <span v-for="option in skill.options || []" :key="option" class="branch">
              {{ option }}
              <button type="button" class="branch-x" :aria-label="`Remove ${option}`" @click="removeBranch(skill, option)">×</button>
            </span>
            <form class="branch-add" @submit.prevent="addBranches(skill)">
              <input v-model="branchDrafts[skill.id]" type="text" class="branch-input" placeholder="+ branch, e.g. Algebra" aria-label="New branch" />
            </form>
          </div>
        </li>
      </ul>
      <p v-else-if="skillsLoaded && !skillError" class="empty">No skills yet — add your first one above.</p>
      <p v-else-if="!skillsLoaded" class="empty">Loading…</p>

      <p class="section-lead skills-note">
        Needs an expiry date, an admin’s confirmation, or should stay internal? Set that in
        <RouterLink to="/custom-fields">Worker settings → Skills</RouterLink>.
      </p>
    </section>

    <p v-if="loadError" class="error-banner panel--next" role="alert">{{ loadError }}</p>

    <section v-else class="panel panel--next">
      <h2 class="section-title">Roles</h2>
      <p class="section-lead">
        The roles your company puts workers in. When you create an event you pick a role, say how many people you
        need and from when to when — every role has its own hours.
      </p>

      <form class="add-row" @submit.prevent="add()">
        <input v-model="newName" type="text" class="field-input add-name" maxlength="255" placeholder="New role, e.g. Waiter" aria-label="New role name" />
        <input v-model="newDescription" type="text" class="field-input add-description" placeholder="What they do (optional)" aria-label="Description (optional)" />
        <button type="submit" class="primary" :disabled="!newName.trim() || busy">Add role</button>
      </form>

      <div v-if="!shiftRoles.length && suggestions.length" class="suggestions">
        <span class="suggestions-label">Quick start — tap to add:</span>
        <button v-for="s in suggestions" :key="s" type="button" class="chip" :disabled="busy" @click="add(s, '')">+ {{ s }}</button>
      </div>

      <p v-if="error" class="error-line" role="alert">{{ error }}</p>

      <ul v-if="shiftRoles.length" class="roles">
        <li v-for="role in shiftRoles" :key="role.id" class="role">
          <input class="role-name" type="text" :value="role.name" maxlength="255" aria-label="Role name" @change="save(role, 'name', $event.target.value)" />
          <input class="role-description" type="text" :value="role.description || ''" placeholder="Description (optional)" aria-label="Description" @change="save(role, 'description', $event.target.value)" />
          <span class="role-used">{{ role.shifts_count ? `used in ${role.shifts_count} shift${role.shifts_count === 1 ? '' : 's'}` : 'not used yet' }}</span>
          <button type="button" class="delete" @click="remove(role)">Delete</button>
        </li>
      </ul>
      <p v-else-if="shiftRolesLoaded" class="empty">No roles yet — add your first one above.</p>
      <p v-else class="empty">Loading…</p>
    </section>

    <section class="panel panel--next">
      <h2 class="section-title">Location</h2>
      <p class="section-lead">
        What kinds of place your events can have. In the event form you pick one of the kinds you switch on here;
        with only one switched on there is nothing to pick.
      </p>

      <label v-for="kind in LOCATION_KINDS" :key="kind.value" class="kind">
        <input v-model="locationTypes" type="checkbox" :value="kind.value" :disabled="!locationLoaded" @change="saveLocation(kind.value)" />
        <span>
          <strong>{{ kind.label }}</strong>
          <span class="kind-hint">{{ kind.hint }}</span>
        </span>
      </label>

      <label class="kind kind--separate">
        <input v-model="requireAddress" type="checkbox" :disabled="!locationLoaded" @change="saveLocation(locationTypes[0])" />
        <span>
          <strong>An event needs an address</strong>
          <span class="kind-hint">Switch off if your events usually have no place (an online event never needs one).</span>
        </span>
      </label>

      <span v-if="locationSaved" class="saved" role="status">Saved ✓</span>
      <p v-if="locationError" class="error-line" role="alert">{{ locationError }}</p>
    </section>

    <section v-if="!loadError" class="panel panel--next">
      <h2 class="section-title">Team chats</h2>
      <p class="section-lead">
        Every team of an event gets its own group chat. Choose how long it is kept once the event is over.
      </p>

      <div class="retention-row">
        <select v-model="retentionChoice" class="field-input retention-select" :disabled="!retentionLoaded" aria-label="Keep team chats" @change="saveRetention">
          <option v-for="c in RETENTION_CHOICES" :key="c.value" :value="c.value">{{ c.label }}</option>
        </select>
        <label v-if="retentionChoice === 'custom'" class="retention-custom">
          <input v-model.number="customDays" type="number" min="0" max="3650" class="field-input retention-days" @change="saveRetention" />
          days after the event
        </label>
        <span v-if="retentionSaved" class="saved" role="status">Saved ✓</span>
      </div>
      <p class="retention-note">{{ retentionNote }}</p>
      <p v-if="retentionError" class="error-line" role="alert">{{ retentionError }}</p>
    </section>

    <ConfirmDialog />
  </AppShell>
</template>

<style scoped>
.page-title {
  font-family: var(--font-display);
  font-weight: 700;
  margin: 0 0 0.35rem;
}

.page-lead {
  color: var(--color-slate);
  margin: 0 0 2rem;
  max-width: 60ch;
}

.error-banner {
  color: var(--color-danger);
  background: rgba(181, 83, 63, 0.08);
  border: 1px solid rgba(181, 83, 63, 0.25);
  border-radius: 8px;
  padding: 0.75rem 1rem;
  font-size: 0.9rem;
}

.panel {
  max-width: 860px;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 10px;
  padding: 1.5rem;
}

.panel--next {
  margin-top: 1.25rem;
}

.kind {
  display: flex;
  gap: 0.7rem;
  align-items: flex-start;
  margin: 0.9rem 0 0;
  cursor: pointer;
}

.kind--separate {
  margin-top: 1.3rem;
  padding-top: 1.1rem;
  border-top: 1px solid var(--color-line);
}

.kind input {
  margin-top: 0.25rem;
}

.kind-hint {
  display: block;
  margin-top: 0.1rem;
  font-size: 0.85rem;
  color: var(--color-slate);
}

.retention-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.8rem;
}

.retention-select {
  min-width: 17rem;
}

.retention-custom {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  font-size: 0.9rem;
}

.retention-days {
  width: 5.5rem;
}

.saved {
  font-size: 0.85rem;
  font-weight: 600;
  color: #2f7d57;
}

.retention-note {
  margin: 0.8rem 0 0;
  max-width: 62ch;
  font-size: 0.85rem;
  color: var(--color-slate);
}

.section-title {
  margin: 0 0 0.3rem;
  font-family: var(--font-display);
  font-size: 1.1rem;
}

.section-lead {
  margin: 0 0 1.2rem;
  max-width: 62ch;
  font-size: 0.9rem;
  color: var(--color-slate);
}

.add-row {
  display: flex;
  flex-wrap: wrap;
  gap: 0.6rem;
}

.field-input {
  box-sizing: border-box;
  padding: 0.55rem 0.7rem;
  border: 1px solid var(--color-line);
  border-radius: 6px;
  font: inherit;
  font-size: 0.92rem;
  background: #fff;
}

.add-name {
  flex: 1 1 14rem;
}

.add-description {
  flex: 2 1 18rem;
}

.primary {
  padding: 0.55rem 1.1rem;
  background: var(--color-amber);
  border: 1px solid var(--color-amber);
  border-radius: 8px;
  font: inherit;
  font-size: 0.9rem;
  font-weight: 700;
  color: var(--color-ink);
  cursor: pointer;
}

.primary:disabled {
  opacity: 0.55;
  cursor: default;
}

.suggestions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
  margin-top: 0.9rem;
}

.suggestions-label {
  font-size: 0.85rem;
  color: var(--color-slate);
}

.chip {
  padding: 0.3rem 0.8rem;
  background: var(--color-paper);
  border: 1px solid var(--color-line);
  border-radius: 999px;
  font: inherit;
  font-size: 0.85rem;
  font-weight: 600;
  cursor: pointer;
}

.chip:hover {
  border-color: var(--color-amber);
}

.error-line {
  margin: 0.8rem 0 0;
  font-size: 0.85rem;
  color: var(--color-danger);
}

.roles {
  list-style: none;
  margin: 1.2rem 0 0;
  padding: 0;
}

.role {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.6rem;
  padding: 0.6rem 0;
  border-top: 1px solid var(--color-line);
}

.role-name,
.role-description {
  box-sizing: border-box;
  padding: 0.4rem 0.5rem;
  border: 1px solid transparent;
  border-radius: 6px;
  font: inherit;
  background: transparent;
}

.role-name {
  flex: 1 1 12rem;
  font-weight: 700;
}

.role-description {
  flex: 2 1 16rem;
  font-size: 0.88rem;
  color: var(--color-slate);
}

.role-name:hover,
.role-name:focus,
.role-description:hover,
.role-description:focus {
  border-color: var(--color-line);
  background: #fff;
}

.role-used {
  flex: 0 0 8.5rem;
  font-size: 0.8rem;
  color: var(--color-slate);
}

.delete {
  padding: 0.2rem 0.4rem;
  background: none;
  border: none;
  font: inherit;
  font-size: 0.85rem;
  font-weight: 600;
  color: var(--color-danger);
  cursor: pointer;
}

.skills {
  list-style: none;
  margin: 1.2rem 0 0;
  padding: 0;
}

.skill {
  padding: 0.7rem 0;
  border-top: 1px solid var(--color-line);
}

.skill--off .role-name {
  color: var(--color-slate);
}

.skill-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.6rem;
}

.skill-type {
  flex: 0 1 18rem;
  padding: 0.35rem 0.5rem;
  font-size: 0.85rem;
}

.off-badge {
  padding: 0.1rem 0.5rem;
  border: 1px solid var(--color-line);
  border-radius: 999px;
  font-size: 0.75rem;
  font-weight: 600;
  color: var(--color-slate);
}

.branches {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.45rem;
  margin: 0.45rem 0 0 0.5rem;
}

.branch {
  display: inline-flex;
  align-items: center;
  gap: 0.3rem;
  padding: 0.2rem 0.3rem 0.2rem 0.7rem;
  background: var(--color-paper);
  border: 1px solid var(--color-line);
  border-radius: 999px;
  font-size: 0.85rem;
  font-weight: 600;
}

.branch-x {
  width: 1.3rem;
  height: 1.3rem;
  padding: 0;
  background: none;
  border: none;
  border-radius: 50%;
  font: inherit;
  line-height: 1;
  color: var(--color-slate);
  cursor: pointer;
}

.branch-x:hover {
  color: var(--color-danger);
}

.branch-input {
  box-sizing: border-box;
  width: 12rem;
  padding: 0.3rem 0.6rem;
  border: 1px dashed var(--color-line);
  border-radius: 999px;
  font: inherit;
  font-size: 0.85rem;
  background: #fff;
}

.skills-note {
  margin: 1.2rem 0 0;
}

.empty {
  margin: 1.2rem 0 0;
  font-size: 0.9rem;
  font-style: italic;
  color: var(--color-slate);
}
</style>
