<script setup>
import { ref, onMounted, computed } from 'vue'
import AppShell from '@/components/layout/AppShell.vue'
import ConfirmDialog from '@/components/ConfirmDialog.vue'
import { useAuthStore } from '@/stores/auth'
import { askConfirm } from '@/utils/confirm'
import { fetchBranches } from '@/api/workers'
import { fetchUsers, fetchRoles, assignRole, removeRole, fetchBranchRestrictions, saveBranchRestrictions } from '@/api/authorization'

const auth = useAuthStore()
// Who may work with which branch: only people who manage branches see this column.
const canBranches = computed(() => auth.can('branches.manage'))
const branches = ref([])
const restrictions = ref({}) // user id => [branch ids]: staff = the only branches they work in (none = every branch); worker = branches besides the home branch
const homes = ref({}) // user id => home branch id (only for workers)

const users = ref([])
const roles = ref([])

const loading = ref(true)
const errorMessage = ref('')
const searchQuery = ref('')

// Which role name is queued up to assign, per user id.
const pendingRoleByUser = ref({})

const roleNames = computed(() => roles.value.map((r) => r.name))

const filteredUsers = computed(() => {
  const q = searchQuery.value.trim().toLowerCase()
  if (!q) return users.value

  return users.value.filter((user) => {
    return (
      user.name.toLowerCase().includes(q) ||
      user.email.toLowerCase().includes(q) ||
      (user.personnel_number || '').toLowerCase().includes(q)
    )
  })
})

async function loadAll() {
  loading.value = true
  errorMessage.value = ''
  try {
    const [u, r] = await Promise.all([fetchUsers(), fetchRoles()])
    users.value = u
    roles.value = r
    if (canBranches.value) {
      const [b, data] = await Promise.all([fetchBranches(), fetchBranchRestrictions()])
      branches.value = b.filter((x) => x.is_active !== false)
      restrictions.value = data?.restrictions || {}
      homes.value = data?.homes || {}
    }
  } catch {
    errorMessage.value = 'Could not load users. Check your connection and try again.'
  } finally {
    loading.value = false
  }
}

onMounted(loadAll)

function availableRolesFor(user) {
  return roleNames.value.filter((name) => !user.roles.includes(name))
}

async function handleAssign(user) {
  const roleName = pendingRoleByUser.value[user.id]
  if (!roleName) return

  await assignRole(user.id, roleName)
  pendingRoleByUser.value[user.id] = ''
  await loadAll()
}

const isAdmin = (user) => user.roles.includes('Company Admin') // always sees every branch
// A worker has a home branch (set in Workers → Employment); what is listed here comes on top of it.
const isWorker = (user) => Object.prototype.hasOwnProperty.call(homes.value, user.id)
const homeIdOf = (user) => homes.value[user.id] ?? null
const branchIdsOf = (user) => {
  if (isAdmin(user)) return []
  const ids = restrictions.value[user.id] || []
  return isWorker(user) ? ids.filter((id) => id !== homeIdOf(user)) : ids
}
const branchName = (id) => branches.value.find((b) => b.id === id)?.name || `#${id}`
const branchesToAdd = (user) => branches.value.filter((b) => !branchIdsOf(user).includes(b.id) && b.id !== homeIdOf(user))

async function setBranches(user, ids) {
  restrictions.value = { ...restrictions.value, [user.id]: await saveBranchRestrictions(user.id, ids) }
}

// Picking a branch adds it right away. The first one makes the user "only this branch".
async function addBranch(user, event) {
  const id = Number(event.target.value)
  event.target.value = ''
  if (id) await setBranches(user, [...branchIdsOf(user), id])
}

async function removeBranch(user, id) {
  const rest = branchIdsOf(user).filter((x) => x !== id)
  // Only for staff: with no branch left they see every branch again.
  if (rest.length === 0 && !isWorker(user)) {
    const ok = await askConfirm({
      title: `Give ${user.name} access to every branch?`,
      message: 'Without a branch this person sees all branches again.',
      confirmLabel: 'Yes, all branches',
      danger: false,
    })
    if (!ok) return
  }
  await setBranches(user, rest)
}

async function handleRemove(user, roleName) {
  await removeRole(user.id, roleName)
  await loadAll()
}
</script>

<template>
  <AppShell>
    <h1 class="page-title">Users</h1>
    <p class="page-lead">
      See who's registered and grant them roles. Manage what each role can do on the
      <RouterLink to="/roles">Roles</RouterLink> page.
    </p>

    <p v-if="errorMessage" class="error-banner" role="alert">{{ errorMessage }}</p>
    <p v-else-if="loading" class="loading-note">Loading…</p>

    <section v-else class="panel">
      <div class="table-toolbar">
        <input
          v-model="searchQuery"
          type="search"
          class="search-input"
          placeholder="Search by name, email, or personnel number…"
        />
        <span class="result-count">{{ filteredUsers.length }} of {{ users.length }}</span>
      </div>

      <table class="users-table">
        <thead>
          <tr>
            <th>#</th>
            <th>Name</th>
            <th>Email</th>
            <th>Roles</th>
            <th>Grant role</th>
            <th v-if="canBranches">Branches</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="user in filteredUsers" :key="user.id">
            <td class="personnel-number">{{ user.personnel_number }}</td>
            <td>{{ user.name }}</td>
            <td>{{ user.email }}</td>
            <td>
              <span v-for="roleName in user.roles" :key="roleName" class="role-chip">
                {{ roleName }}
                <button
                  class="role-chip-remove"
                  :aria-label="`Remove ${roleName} from ${user.name}`"
                  @click="handleRemove(user, roleName)"
                >
                  ×
                </button>
              </span>
              <span v-if="user.roles.length === 0" class="no-roles">No roles yet</span>
            </td>
            <td>
              <div class="grant-row">
                <select v-model="pendingRoleByUser[user.id]" class="role-select">
                  <option value="" disabled>Choose a role…</option>
                  <option v-for="name in availableRolesFor(user)" :key="name" :value="name">
                    {{ name }}
                  </option>
                </select>
                <button
                  class="grant-button"
                  :disabled="!pendingRoleByUser[user.id]"
                  @click="handleAssign(user)"
                >
                  Add
                </button>
              </div>
            </td>
            <td v-if="canBranches">
              <span v-if="isWorker(user) && homeIdOf(user)" class="role-chip role-chip--home" title="Home branch: change it in Workers → Employment">
                {{ branchName(homeIdOf(user)) }} · home
              </span>
              <span v-for="id in branchIdsOf(user)" :key="id" class="role-chip">
                {{ branchName(id) }}
                <button class="role-chip-remove" :aria-label="`Remove ${branchName(id)} from ${user.name}`" @click="removeBranch(user, id)">×</button>
              </span>
              <span v-if="!isWorker(user) && branchIdsOf(user).length === 0" class="no-roles">All branches<template v-if="isAdmin(user)"> (admin)</template></span>
              <span v-if="isWorker(user) && !homeIdOf(user) && branchIdsOf(user).length === 0" class="no-roles">No branch yet</span>
              <select v-if="!isAdmin(user) && branchesToAdd(user).length" class="role-select branch-select" @change="addBranch(user, $event)">
                <option value="">+ Add branch…</option>
                <option v-for="b in branchesToAdd(user)" :key="b.id" :value="b.id">{{ b.name }}</option>
              </select>
            </td>
          </tr>

          <tr v-if="filteredUsers.length === 0">
            <td :colspan="canBranches ? 6 : 5" class="empty-row">No users match "{{ searchQuery }}".</td>
          </tr>
        </tbody>
      </table>
      <p v-if="canBranches" class="branch-note">
        Staff: nothing chosen means every branch (like an admin). Choose one or more and the person only sees the workers, events,
        shifts and hours of those branches. Workers: the home branch (set in Workers → Employment) plus the branches you add here — the
        worker sees and can apply for the shifts of all of them.
      </p>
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
}

.page-lead :deep(a) {
  color: var(--color-amber-dark);
  font-weight: 600;
}

.error-banner {
  color: var(--color-danger);
  background: rgba(181, 83, 63, 0.08);
  border: 1px solid rgba(181, 83, 63, 0.25);
  border-radius: 8px;
  padding: 0.75rem 1rem;
}

.loading-note {
  color: var(--color-slate);
}

.panel {
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 10px;
  padding: 1.5rem;
}

.table-toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 1rem;
  margin-bottom: 1.1rem;
}

.search-input {
  flex: 1;
  max-width: 340px;
  padding: 0.5rem 0.8rem;
  font-size: 0.88rem;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  outline: none;
}

.search-input:focus-visible {
  border-color: var(--color-amber);
  box-shadow: 0 0 0 3px rgba(224, 151, 58, 0.25);
}

.result-count {
  font-size: 0.8rem;
  color: var(--color-slate);
  white-space: nowrap;
}

.users-table {
  width: 100%;
  border-collapse: collapse;
}

.users-table th {
  text-align: left;
  font-size: 0.78rem;
  text-transform: uppercase;
  letter-spacing: 0.03em;
  color: var(--color-slate);
  padding: 0 0.75rem 0.6rem;
  border-bottom: 1px solid var(--color-line);
}

.users-table td {
  padding: 0.75rem;
  border-bottom: 1px solid var(--color-line);
  font-size: 0.9rem;
  vertical-align: middle;
}

.personnel-number {
  font-family: var(--font-mono);
  font-size: 0.82rem;
  color: var(--color-slate);
}

.empty-row {
  text-align: center;
  color: var(--color-slate);
  font-style: italic;
  padding: 1.5rem 0;
}

.role-chip {
  display: inline-flex;
  align-items: center;
  gap: 0.3rem;
  background: rgba(224, 151, 58, 0.14);
  color: var(--color-amber-dark);
  font-size: 0.8rem;
  font-weight: 600;
  padding: 0.2rem 0.55rem;
  border-radius: 999px;
  margin: 0.15rem 0.3rem 0.15rem 0;
}

.role-chip-remove {
  background: none;
  border: none;
  color: inherit;
  font-size: 0.95rem;
  line-height: 1;
  cursor: pointer;
  padding: 0;
}

.role-chip--home {
  background: rgba(0, 0, 0, 0.06);
  color: var(--color-slate);
}

.branch-select {
  margin-left: 0.4rem;
}

.branch-note {
  margin: 1rem 0 0;
  font-size: 0.8rem;
  line-height: 1.5;
  color: var(--color-slate);
}

.no-roles {
  color: var(--color-slate);
  font-size: 0.85rem;
  font-style: italic;
}

.grant-row {
  display: flex;
  gap: 0.5rem;
}

.role-select {
  font-size: 0.85rem;
  padding: 0.35rem 0.5rem;
  border: 1px solid var(--color-line);
  border-radius: 6px;
  background: #fff;
}

.grant-button {
  font-size: 0.8rem;
  font-weight: 600;
  padding: 0.35rem 0.7rem;
  color: var(--color-ink);
  background: var(--color-paper);
  border: 1px solid var(--color-line);
  border-radius: 6px;
  cursor: pointer;
}

.grant-button:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}
</style>
