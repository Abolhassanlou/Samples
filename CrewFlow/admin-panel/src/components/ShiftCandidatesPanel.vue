<script setup>
// "Find workers" for one shift: everyone who could be assigned, best match
// first, with why — qualifications, how much of the shift's time they've
// offered, and clashes with other bookings — and an Assign button. For a shift
// the dispatcher fills by hand the assigned worker then confirms; on an open
// shift this is a shortcut past waiting for applications.
import { ref, computed, onMounted, watch } from 'vue'
import { fetchShiftCandidates, createAssignment } from '@/api/shifts'
import {
  availabilityText,
  cannotAssignReason,
  groupCandidates,
  qualificationText,
  spansSeveralDays,
  STATUS_LABELS,
} from '@/utils/shiftCandidates'

const props = defineProps({
  shift: { type: Object, required: true },
})
const emit = defineEmits(['changed'])

const data = ref(null)
const loading = ref(true)
const loadError = ref('')
const assigningId = ref(null)
const assignError = ref('')
const showOthers = ref(false)
let latestRequest = 0

const multiDay = computed(() => spansSeveralDays(props.shift))
const groups = computed(() => groupCandidates(data.value?.candidates ?? []))
const requirements = computed(() => data.value?.requirements ?? [])
// Everyone not ready to assign stays collapsed so it doesn't bury the useful ones.
const blocks = computed(() => [
  { key: 'best', title: 'Available & qualified', rows: groups.value.best, collapsible: false },
  { key: 'partial', title: 'Partly available', rows: groups.value.partial, collapsible: false },
  { key: 'others', title: 'Not free, busy or missing a qualification', rows: groups.value.others, collapsible: true },
].filter((block) => block.rows.length > 0))
const isAssignMode = computed(() => props.shift.staffing_mode === 'assign')

async function load() {
  const request = ++latestRequest
  loading.value = true
  loadError.value = ''
  try {
    const result = await fetchShiftCandidates(props.shift.id)
    if (request !== latestRequest) return
    data.value = result
  } catch (error) {
    if (request !== latestRequest) return
    loadError.value = error.response?.data?.message || 'Could not load workers. Check your connection and try again.'
  } finally {
    if (request === latestRequest) loading.value = false
  }
}

onMounted(load)
// The shift's time or requirements were edited while the panel stayed open.
watch(() => [props.shift.starts_at, props.shift.ends_at, props.shift.qualification_policy], load)

async function assign(candidate) {
  assigningId.value = candidate.user_id
  assignError.value = ''
  try {
    await createAssignment(props.shift.id, { worker_id: candidate.user_id })
    emit('changed') // the shift's filled count/status just changed
    await load()
  } catch (error) {
    assignError.value = error.response?.data?.message || 'Could not assign this worker.'
  } finally {
    assigningId.value = null
  }
}
</script>

<template>
  <div class="panel">
    <header class="panel-head">
      <h4 class="panel-title">Find workers</h4>
      <p class="panel-sub">
        <template v-if="isAssignMode">You assign, then each worker confirms. Workers can't see or apply for this shift.</template>
        <template v-else>This shift is open — workers can apply too; assigning here skips the wait.</template>
      </p>
      <p class="req-line">
        <span class="req-label">Requires:</span>
        <template v-if="requirements.length">
          <span v-for="name in requirements" :key="name" class="req-chip">{{ name }}</span>
        </template>
        <span v-else class="req-none">no specific qualification</span>
      </p>
    </header>

    <p v-if="loading && !data" class="note">Loading…</p>
    <p v-else-if="loadError" class="error" role="alert">
      {{ loadError }} <button type="button" class="link" @click="load">Try again</button>
    </p>

    <template v-else-if="data">
      <p v-if="assignError" class="error" role="alert">{{ assignError }}</p>

      <p v-if="!groups.best.length && !groups.partial.length" class="note">
        Nobody is free for this shift and qualified for it.
        <template v-if="groups.others.length"> Everyone else is listed below.</template>
      </p>

      <section v-for="block in blocks" :key="block.key" class="block">
        <button
          v-if="block.collapsible"
          type="button"
          class="others-toggle"
          :aria-expanded="showOthers"
          @click="showOthers = !showOthers"
        >
          {{ showOthers ? '▾' : '▸' }} {{ block.title }} <span class="count">{{ block.rows.length }}</span>
        </button>
        <h5 v-else class="block-title">{{ block.title }} <span class="count">{{ block.rows.length }}</span></h5>

        <ul v-if="!block.collapsible || showOthers" class="rows">
          <li v-for="c in block.rows" :key="c.user_id" class="row" :class="{ 'row--muted': block.collapsible }">
            <div class="who">
              <div class="line-1">
                <span class="name">{{ c.name }}</span>
                <span class="number">{{ c.number }}</span>
                <span v-if="c.home_branch_name" class="branch" :class="{ 'branch--same': c.same_branch }">{{ c.home_branch_name }}</span>
                <span v-if="c.status" class="chip chip--status">{{ STATUS_LABELS[c.status] }}</span>
                <span v-if="c.conflict" class="chip chip--busy" :title="`Already booked on “${c.conflict.title}”`">Busy: {{ c.conflict.title }}</span>
              </div>
              <div class="line-2">
                <span>{{ availabilityText(c, multiDay) }}</span>
                <span v-if="qualificationText(c, requirements)" :class="c.qualified ? 'ok' : 'bad'">· {{ qualificationText(c, requirements) }}</span>
              </div>
            </div>
            <button
              type="button"
              class="assign-button"
              :disabled="!c.can_assign || assigningId === c.user_id"
              :title="cannotAssignReason(c)"
              @click="assign(c)"
            >
              {{ assigningId === c.user_id ? 'Assigning…' : 'Assign' }}
            </button>
          </li>
        </ul>
      </section>

      <p v-if="data.not_assignable_count" class="footnote">
        {{ data.not_assignable_count }} other worker{{ data.not_assignable_count === 1 ? '' : 's' }} can't be assigned at all
        (employment not active, work authorization not valid, or no active contract) and aren't listed.
      </p>
    </template>
  </div>
</template>

<style scoped>
.panel {
  background: var(--color-paper);
  border: 1px solid var(--color-line);
  border-radius: 10px;
  padding: 1rem 1.25rem;
}

.panel-title {
  font-family: var(--font-display);
  font-size: 0.95rem;
  margin: 0 0 0.2rem;
}

.panel-sub {
  margin: 0 0 0.5rem;
  font-size: 0.8rem;
  color: var(--color-slate);
}

.req-line {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.35rem;
  margin: 0 0 1rem;
  font-size: 0.8rem;
}

.req-label {
  font-weight: 600;
}

.req-chip {
  background: rgba(224, 151, 58, 0.14);
  color: var(--color-amber-dark);
  font-weight: 600;
  font-size: 0.76rem;
  padding: 0.12rem 0.55rem;
  border-radius: 999px;
}

.req-none {
  color: var(--color-slate);
  font-style: italic;
}

.block + .block {
  margin-top: 1rem;
}

.block-title {
  margin: 0 0 0.4rem;
  font-size: 0.78rem;
  font-weight: 700;
  color: var(--color-slate);
  text-transform: uppercase;
  letter-spacing: 0.03em;
}

.count {
  margin-left: 0.3rem;
  font-weight: 600;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 999px;
  padding: 0 0.45rem;
}

.rows {
  list-style: none;
  margin: 0;
  padding: 0;
}

.row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 1rem;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  padding: 0.6rem 0.85rem;
  margin-bottom: 0.4rem;
}

.row--muted {
  opacity: 0.8;
}

.line-1 {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0.25rem 0.5rem;
}

.name {
  font-weight: 700;
}

.number {
  font-family: var(--font-mono);
  font-size: 0.75rem;
  color: var(--color-slate);
}

.branch {
  font-size: 0.76rem;
  color: var(--color-slate);
}

.branch--same {
  color: var(--color-green);
  font-weight: 600;
}

.line-2 {
  margin-top: 0.15rem;
  font-size: 0.8rem;
  color: var(--color-slate);
}

.ok {
  color: var(--color-green);
  font-weight: 600;
}

.bad {
  color: var(--color-danger);
  font-weight: 600;
}

.chip {
  font-size: 0.68rem;
  font-weight: 600;
  padding: 0.05rem 0.5rem;
  border-radius: 999px;
}

.chip--status {
  background: rgba(76, 139, 108, 0.13);
  color: var(--color-green);
}

.chip--busy {
  background: rgba(224, 151, 58, 0.24);
  color: var(--color-ink);
}

.assign-button {
  flex-shrink: 0;
  font-size: 0.8rem;
  font-weight: 600;
  padding: 0.4rem 0.9rem;
  color: var(--color-ink);
  background: var(--color-amber);
  border: 0;
  border-radius: 8px;
  cursor: pointer;
}

.assign-button:hover:not(:disabled) {
  background: var(--color-amber-dark);
}

.assign-button:disabled {
  opacity: 0.45;
  cursor: default;
}

.assign-button:focus-visible,
.others-toggle:focus-visible,
.link:focus-visible {
  outline: none;
  box-shadow: 0 0 0 3px rgba(224, 151, 58, 0.35);
}

.others-toggle {
  background: none;
  border: 0;
  padding: 0.2rem 0;
  margin-bottom: 0.4rem;
  font: inherit;
  font-size: 0.8rem;
  font-weight: 600;
  color: var(--color-slate);
  cursor: pointer;
}

.note {
  font-size: 0.85rem;
  color: var(--color-slate);
  font-style: italic;
  margin: 0.5rem 0;
}

.error {
  color: var(--color-danger);
  background: rgba(181, 83, 63, 0.08);
  border: 1px solid rgba(181, 83, 63, 0.25);
  border-radius: 8px;
  padding: 0.55rem 0.8rem;
  font-size: 0.85rem;
  margin: 0 0 0.75rem;
}

.link {
  background: none;
  border: 0;
  padding: 0;
  font: inherit;
  font-weight: 700;
  color: inherit;
  text-decoration: underline;
  cursor: pointer;
}

.footnote {
  margin: 1rem 0 0;
  font-size: 0.76rem;
  color: var(--color-slate);
}

@media (max-width: 560px) {
  .row {
    flex-direction: column;
    align-items: stretch;
  }
}
</style>
