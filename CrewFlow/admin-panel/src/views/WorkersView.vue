<script setup>
import { ref, onMounted, computed, watch } from 'vue'
import AppShell from '@/components/layout/AppShell.vue'
import WorkerWeekModal from '@/components/WorkerWeekModal.vue'
import { describeWorkAuthorizationChange } from '@/utils/workAuthorizationChange'
import { assignabilityIssues, hasAvailabilityThisWeek } from '@/utils/workerWeek'
import { fetchWorkers, fetchQualifications, fetchBranches } from '@/api/workers'

const workers = ref([])
const qualifications = ref([])
const branches = ref([])

const loading = ref(true)
const errorMessage = ref('')

const search = ref('')
const qualificationId = ref('')
const branchId = ref('')
const workTimeModel = ref('')
const nightShift = ref(false)
const eligibleOnly = ref(false)
const availableDate = ref('') // YYYY-MM-DD
const time = ref('')
const workAuthorizationStatus = ref('')
const changedByWorker = ref(false) // the review queue: confirmed documents the worker has since changed

const openWorker = ref(null) // the worker whose week is open in the popup

const hasTimeFilter = computed(() => !!availableDate.value && !!time.value)
const timeFilterIncomplete = computed(() => !!availableDate.value !== !!time.value)

async function loadOptions() {
  const [q, b] = await Promise.all([fetchQualifications(), fetchBranches()])
  qualifications.value = q
  branches.value = b
}

async function loadWorkers() {
  loading.value = true
  errorMessage.value = ''
  try {
    workers.value = await fetchWorkers({
      search: search.value,
      qualificationId: qualificationId.value,
      branchId: branchId.value,
      workTimeModel: workTimeModel.value,
      nightShift: nightShift.value,
      eligibleOnly: eligibleOnly.value,
      date: availableDate.value,
      time: hasTimeFilter.value ? time.value : '',
      workAuthorizationStatus: workAuthorizationStatus.value,
      workAuthorizationChanged: changedByWorker.value,
    })
  } catch {
    errorMessage.value = 'Could not load workers. Check your connection and try again.'
  } finally {
    loading.value = false
  }
}

onMounted(async () => {
  await loadOptions()
  await loadWorkers()
})

// Re-query whenever a filter changes, except while the date/time pair is
// half-filled (avoids firing a request with only one of the two set).
watch(
  [search, qualificationId, branchId, workTimeModel, nightShift, eligibleOnly, availableDate, time, workAuthorizationStatus, changedByWorker],
  () => {
    if (timeFilterIncomplete.value) return
    loadWorkers()
  },
)

// Hover text for the "Changed by worker" badge — when, and what the admin had confirmed before.
function changeSummary(worker) {
  const change = describeWorkAuthorizationChange(worker.work_authorization_change)
  return change ? `Changed on ${change.when} — before: ${change.before}` : ''
}

// The list's one-word status: any availability in the current week.
function isAvailable(worker) {
  return hasAvailabilityThisWeek(worker.availability)
}

function issuesText(worker) {
  return assignabilityIssues(worker).join(' · ')
}
</script>

<template>
  <AppShell>
    <div class="page-header">
      <div>
        <h1 class="page-title">Workers</h1>
        <p class="page-lead">
          Find who's qualified, in the right branch, and free at a given time — for staffing a shift.
        </p>
      </div>
      <RouterLink to="/workers/invite" class="add-button">+ Invite worker</RouterLink>
    </div>

    <section class="panel">
      <div class="filters">
        <input v-model="search" type="search" class="filter-input" placeholder="Search name, email, personnel/employee #…" />

        <select v-model="qualificationId" class="filter-input">
          <option value="">Any qualification</option>
          <option v-for="q in qualifications" :key="q.id" :value="q.id">{{ q.name }}</option>
        </select>

        <select v-model="branchId" class="filter-input">
          <option value="">Any branch</option>
          <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
        </select>

        <select v-model="workTimeModel" class="filter-input">
          <option value="">Any work time model</option>
          <option value="full_time">Vollzeit</option>
          <option value="part_time">Teilzeit</option>
          <option value="casual">Fallweise Beschäftigung</option>
        </select>

        <select v-model="workAuthorizationStatus" class="filter-input">
          <option value="">Any work authorization status</option>
          <option value="pending">Pending</option>
          <option value="valid">Valid</option>
          <option value="expired">Expired</option>
          <option value="not_required">Not required</option>
          <option value="rejected">Rejected</option>
        </select>

        <label class="night-filter">
          <input type="checkbox" v-model="nightShift" />
          Works night shifts
        </label>

        <label class="night-filter">
          <input type="checkbox" v-model="changedByWorker" />
          Documents changed by worker
        </label>

        <label class="night-filter">
          <input type="checkbox" v-model="eligibleOnly" />
          Assignable right now
        </label>

        <input v-model="availableDate" type="date" class="filter-input" title="Available on this date" />

        <input v-model="time" type="time" class="filter-input" title="…at this time" />
      </div>
      <p v-if="timeFilterIncomplete" class="filter-hint">
        Pick both a date and a time to filter by availability.
      </p>
    </section>

    <p v-if="errorMessage" class="error-banner" role="alert">{{ errorMessage }}</p>
    <p v-else-if="loading" class="loading-note">Loading…</p>

    <section v-else class="panel results-panel">
      <p class="result-count">{{ workers.length }} worker{{ workers.length === 1 ? '' : 's' }} found</p>

      <div v-if="workers.length" class="list-head" aria-hidden="true">
        <span>Worker</span>
        <span class="col-branch">Branch</span>
        <span class="col-status">This week</span>
      </div>

      <ul v-if="workers.length" class="worker-list">
        <li v-for="worker in workers" :key="worker.user_id">
          <button type="button" class="worker-row" @click="openWorker = worker">
            <span class="cell-name">
              <span class="worker-name">{{ worker.name }}</span>
              <span class="worker-personnel">{{ worker.employee_number || worker.personnel_number }}</span>
              <span v-if="worker.works_night_shifts" class="mini-badge" title="Works night shifts">🌙</span>
              <span
                v-if="worker.work_authorization_change"
                class="mini-badge mini-badge--changed"
                :title="changeSummary(worker)"
              >
                Changed by worker
              </span>
              <span
                v-if="issuesText(worker)"
                class="mini-badge mini-badge--issue"
                :title="issuesText(worker)"
              >
                Not assignable
              </span>
            </span>
            <span class="cell-branch">
              {{ worker.home_branch_name || '—' }}
              <span v-if="worker.extra_branch_names?.length" class="branch-extra">+ {{ worker.extra_branch_names.join(', ') }}</span>
            </span>
            <span class="cell-status">
              <span
                class="pill"
                :class="isAvailable(worker) ? 'pill--on' : 'pill--off'"
                :title="isAvailable(worker) ? 'Has availability this week' : 'No availability this week'"
              >
                {{ isAvailable(worker) ? 'Available' : 'No availability' }}
              </span>
              <span class="chevron" aria-hidden="true">›</span>
            </span>
          </button>
        </li>
      </ul>

      <p v-else class="empty-note">No workers match these filters.</p>
    </section>

    <WorkerWeekModal
      v-if="openWorker"
      :worker="openWorker"
      :start-date="availableDate"
      @close="openWorker = null"
    />
  </AppShell>
</template>

<style scoped>
.page-title {
  font-family: var(--font-display);
  font-weight: 700;
  margin: 0 0 0.35rem;
}

.page-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 1rem;
}

.add-button {
  flex-shrink: 0;
  font-size: 0.85rem;
  font-weight: 600;
  padding: 0.5rem 1rem;
  color: var(--color-ink);
  background: var(--color-amber);
  border-radius: 8px;
  text-decoration: none;
  white-space: nowrap;
}

.add-button:hover {
  background: var(--color-amber-dark);
}

.page-lead {
  color: var(--color-slate);
  margin: 0 0 1.5rem;
  max-width: 60ch;
}

.panel {
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 10px;
  padding: 1.25rem 1.5rem;
  margin-bottom: 1.5rem;
}

.filters {
  display: flex;
  flex-wrap: wrap;
  gap: 0.6rem;
}

.filter-input {
  padding: 0.5rem 0.7rem;
  font-size: 0.85rem;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  background: #fff;
  min-width: 150px;
}

.filter-input:focus-visible {
  border-color: var(--color-amber);
  box-shadow: 0 0 0 3px rgba(224, 151, 58, 0.25);
  outline: none;
}

.night-filter {
  display: flex;
  align-items: center;
  gap: 0.4rem;
  font-size: 0.85rem;
  padding: 0 0.3rem;
}

.filter-hint {
  margin: 0.6rem 0 0;
  font-size: 0.8rem;
  color: var(--color-amber-dark);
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

.result-count {
  font-size: 0.8rem;
  color: var(--color-slate);
  margin: 0 0 1rem;
}

.list-head,
.worker-row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 9rem 11.5rem;
  align-items: center;
  gap: 1rem;
}

.list-head {
  padding: 0 0.9rem 0.4rem;
  font-size: 0.72rem;
  font-weight: 600;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: var(--color-slate);
  border-bottom: 1px solid var(--color-line);
}

.col-status {
  text-align: right;
  padding-right: 1.4rem;
}

.worker-list {
  list-style: none;
  margin: 0;
  padding: 0;
}

.worker-row {
  width: 100%;
  padding: 0.6rem 0.9rem;
  border: 0;
  border-bottom: 1px solid var(--color-line);
  background: transparent;
  text-align: left;
  font-size: 0.88rem;
  color: inherit;
  cursor: pointer;
}

.worker-row:hover {
  background: rgba(224, 151, 58, 0.07);
}

.worker-row:focus-visible {
  outline: none;
  background: rgba(224, 151, 58, 0.07);
  box-shadow: inset 0 0 0 2px var(--color-amber);
}

.cell-name {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0.25rem 0.5rem;
  min-width: 0;
}

.worker-name {
  font-weight: 700;
}

.worker-personnel {
  font-family: var(--font-mono);
  font-size: 0.75rem;
  color: var(--color-slate);
}

.cell-branch {
  color: var(--color-slate);
  font-size: 0.82rem;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.cell-status {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 0.6rem;
}

.chevron {
  color: var(--color-slate);
  font-size: 1.1rem;
  width: 0.8rem;
}

.pill {
  font-size: 0.74rem;
  font-weight: 600;
  padding: 0.18rem 0.65rem;
  border-radius: 999px;
  white-space: nowrap;
}

.pill--on {
  color: var(--color-green);
  background: rgba(76, 139, 108, 0.13);
}

.pill--off {
  color: var(--color-slate);
  background: rgba(74, 90, 106, 0.1);
}

.mini-badge {
  font-size: 0.68rem;
  font-weight: 600;
  padding: 0.05rem 0.45rem;
  border-radius: 999px;
  background: rgba(224, 151, 58, 0.2);
  color: var(--color-ink);
}

.mini-badge--changed {
  background: rgba(224, 151, 58, 0.24);
}

.mini-badge--issue {
  color: var(--color-danger);
  background: rgba(181, 83, 63, 0.12);
}

@media (max-width: 640px) {
  .list-head,
  .worker-row {
    grid-template-columns: minmax(0, 1fr) auto;
  }

  .col-branch,
  .cell-branch {
    display: none;
  }

  .col-status {
    padding-right: 0;
  }
}

.empty-note {
  text-align: center;
  color: var(--color-slate);
  font-style: italic;
  padding: 1.5rem 0;
}

.branch-extra {
  display: block;
  font-size: 0.78rem;
  color: var(--color-slate);
}
</style>
