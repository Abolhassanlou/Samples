<script setup>
// Event settings — what a company defines once and then reuses in every event.
// For now: the roles ("Waiter", "Bartender", "Driver" …). In an event you pick a role,
// say how many people you need and from when to when; each role has its own hours.
import { ref, computed, onMounted } from 'vue'
import AppShell from '@/components/layout/AppShell.vue'
import ConfirmDialog from '@/components/ConfirmDialog.vue'
import { askConfirm } from '@/utils/confirm'
import { fetchCompanySettings, updateCompanySettings } from '@/api/companySettings'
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

onMounted(async () => {
  await loadShiftRoles(true)
  if (!shiftRolesLoaded.value) loadError.value = 'Could not load the roles. Check your connection and try again.'
  try {
    applyRetention((await fetchCompanySettings()).team_chat_retention_days)
  } catch {
    retentionError.value = 'Could not load the chat setting.'
  } finally {
    retentionLoaded.value = true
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

    <p v-if="loadError" class="error-banner" role="alert">{{ loadError }}</p>

    <section v-else class="panel">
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

.empty {
  margin: 1.2rem 0 0;
  font-size: 0.9rem;
  font-style: italic;
  color: var(--color-slate);
}
</style>
