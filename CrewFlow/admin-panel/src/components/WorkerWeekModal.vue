<script setup>
// One worker, one week: when they're free, what's already booked, and their
// qualifications — with ‹ › to step week by week. Opened from the Workers list.
import { ref, computed, onMounted, onBeforeUnmount } from 'vue'
import { fetchAvailabilityRange, fetchReservedTimes, fetchWeeklyTemplate, fetchWorkerQualifications } from '@/api/workers'
import { addDays, assignabilityIssues, buildWeek, fromKey, mondayOf, toKey, weekLabel } from '@/utils/workerWeek'

// `worker` needs at least { user_id, name }. From the Workers list it arrives with
// `availability` (weekly template + near-term dated rows) and `qualifications`
// already attached; from the worker's detail page it doesn't, so the popup
// fetches those two itself.
const props = defineProps({
  worker: { type: Object, required: true },
  // 'YYYY-MM-DD' — open on the week containing this day (default: this week)
  startDate: { type: String, default: '' },
})
const emit = defineEmits(['close'])

const weekStart = ref(mondayOf(props.startDate ? fromKey(props.startDate) : new Date()))
const dated = ref([])
const booked = ref([])
const loading = ref(true)
const errorMessage = ref('')
const bookedUnavailable = ref(false) // the caller may not be allowed to see booked hours

const closeButton = ref(null)
let latestRequest = 0

// null = not known yet (fetched with the first week).
const weeklyRows = ref(Array.isArray(props.worker.availability) ? props.worker.availability.filter((s) => !s.date) : null)
const qualifications = ref(Array.isArray(props.worker.qualifications) ? props.worker.qualifications : null)

const weekly = computed(() => weeklyRows.value ?? [])
const days = computed(() => buildWeek(weekStart.value, { dated: dated.value, weekly: weekly.value, booked: booked.value }))
const todayKey = toKey(new Date())
const isThisWeek = computed(() => toKey(weekStart.value) === toKey(mondayOf(new Date())))
const issues = computed(() => assignabilityIssues(props.worker))
const hasAnything = computed(() => days.value.some((d) => d.available.length || d.booked.length))

async function load() {
  const request = ++latestRequest
  loading.value = true
  errorMessage.value = ''

  const from = toKey(weekStart.value)
  const to = toKey(addDays(weekStart.value, 6))
  const userId = props.worker.user_id

  // Independent calls: a refused "booked" lookup shouldn't hide availability.
  const [availability, reserved, template] = await Promise.allSettled([
    fetchAvailabilityRange(userId, from, to),
    fetchReservedTimes(userId, from, to),
    weeklyRows.value === null ? fetchWeeklyTemplate(userId) : Promise.resolve(null),
  ])

  if (request !== latestRequest) return // the user already moved to another week

  if (template.status === 'fulfilled' && template.value) weeklyRows.value = template.value

  if (availability.status === 'fulfilled' && template.status === 'fulfilled') {
    dated.value = availability.value
  } else {
    dated.value = []
    errorMessage.value = 'Could not load this week. Check your connection and try again.'
  }

  bookedUnavailable.value = reserved.status !== 'fulfilled'
  booked.value = reserved.status === 'fulfilled' ? reserved.value : []

  loading.value = false
}

function step(weeks) {
  weekStart.value = addDays(weekStart.value, weeks * 7)
  load()
}

function today() {
  weekStart.value = mondayOf(new Date())
  load()
}

function onKeydown(event) {
  if (event.key === 'Escape') emit('close')
  else if (event.key === 'ArrowLeft') step(-1)
  else if (event.key === 'ArrowRight') step(1)
}

async function loadQualifications() {
  if (qualifications.value !== null) return
  try {
    const rows = await fetchWorkerQualifications(props.worker.user_id)
    // Lapsed ones and claims nobody has verified yet don't count, so they aren't listed here.
    qualifications.value = rows.filter((r) => !r.is_expired && r.is_verified).map((r) => ({ id: r.qualification_id, name: r.qualification_name }))
  } catch {
    // The chips are a nicety — leave them out rather than show a wrong "none on file".
  }
}

onMounted(() => {
  document.addEventListener('keydown', onKeydown)
  document.body.style.overflow = 'hidden'
  closeButton.value?.focus()
  load()
  loadQualifications()
})

onBeforeUnmount(() => {
  document.removeEventListener('keydown', onKeydown)
  document.body.style.overflow = ''
})

function dayHeading(day) {
  return day.date.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' })
}
</script>

<template>
  <Teleport to="body">
    <div class="backdrop" @click.self="emit('close')">
      <section class="dialog" role="dialog" aria-modal="true" :aria-label="`${worker.name} — availability`">
        <header class="dialog-header">
          <div class="who">
            <h2 class="who-name">{{ worker.name }}</h2>
            <p class="who-meta">
              <span class="who-number">{{ worker.employee_number || worker.personnel_number }}</span>
              <span>· {{ worker.home_branch_name || 'No branch set' }}</span>
              <span v-if="worker.email">· {{ worker.email }}</span>
              <span v-if="worker.phone">· {{ worker.phone }}</span>
            </p>
          </div>
          <button ref="closeButton" type="button" class="close-button" aria-label="Close" @click="emit('close')">✕</button>
        </header>

        <div v-if="qualifications" class="quals">
          <span v-if="!qualifications.length" class="no-quals">No qualifications on file</span>
          <span v-for="q in qualifications" :key="q.id" class="qual-chip">{{ q.name }}</span>
        </div>

        <p v-if="issues.length" class="issues" role="note">Not assignable right now: {{ issues.join(' · ') }}</p>

        <div class="week-nav">
          <button type="button" class="nav-button" aria-label="Previous week" @click="step(-1)">‹</button>
          <div class="week-title">
            <strong>{{ weekLabel(weekStart) }}</strong>
            <span v-if="isThisWeek" class="this-week">This week</span>
          </div>
          <button type="button" class="nav-button" aria-label="Next week" @click="step(1)">›</button>
          <button v-if="!isThisWeek" type="button" class="today-button" @click="today">This week</button>
        </div>

        <p v-if="errorMessage" class="error-banner" role="alert">{{ errorMessage }}</p>

        <ul class="days" :class="{ 'days--loading': loading }" :aria-busy="loading">
          <li v-for="day in days" :key="day.key" class="day" :class="{ 'day--today': day.key === todayKey }">
            <span class="day-name">{{ dayHeading(day) }}</span>
            <span class="day-slots">
              <span
                v-for="(slot, i) in day.available"
                :key="`a${i}`"
                class="chip chip--free"
                :class="{ 'chip--weekly': slot.weekly }"
                :title="slot.weekly ? 'Standing weekly availability' : 'Available'"
              >
                {{ slot.start }}–{{ slot.end }}<small v-if="slot.weekly"> weekly</small>
              </span>
              <span
                v-for="(slot, i) in day.booked"
                :key="`b${i}`"
                class="chip chip--booked"
                :title="`Booked: ${slot.label}`"
              >
                {{ slot.start }}–{{ slot.end }} · {{ slot.label }}
              </span>
              <span v-if="!day.available.length && !day.booked.length" class="none">—</span>
            </span>
          </li>
        </ul>

        <p v-if="!loading && !errorMessage && !hasAnything" class="empty-note">Nothing set for this week.</p>

        <footer class="dialog-footer">
          <span class="legend"><i class="dot dot--free" /> Available</span>
          <span class="legend"><i class="dot dot--booked" /> Booked on a shift</span>
          <span v-if="bookedUnavailable" class="legend legend--note">Booked hours aren't available to your role.</span>
          <RouterLink :to="`/workers/${worker.user_id}`" class="profile-link" @click="emit('close')">Open full profile →</RouterLink>
        </footer>
      </section>
    </div>
  </Teleport>
</template>

<style scoped>
.backdrop {
  position: fixed;
  inset: 0;
  z-index: 50;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 1rem;
  background: rgba(28, 37, 48, 0.45);
}

.dialog {
  width: min(40rem, 100%);
  max-height: calc(100vh - 2rem);
  overflow-y: auto;
  background: #fff;
  border-radius: 12px;
  box-shadow: 0 20px 50px rgba(28, 37, 48, 0.3);
  padding: 1.25rem 1.5rem 1rem;
}

.dialog-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 1rem;
}

.who-name {
  font-family: var(--font-display);
  font-size: 1.2rem;
  margin: 0 0 0.2rem;
}

.who-meta {
  margin: 0;
  font-size: 0.82rem;
  color: var(--color-slate);
  overflow-wrap: anywhere;
}

.who-number {
  font-family: var(--font-mono);
}

.close-button {
  flex-shrink: 0;
  width: 2rem;
  height: 2rem;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  background: #fff;
  color: var(--color-slate);
  cursor: pointer;
}

.close-button:hover {
  border-color: var(--color-amber);
}

.close-button:focus-visible,
.nav-button:focus-visible,
.today-button:focus-visible,
.profile-link:focus-visible {
  outline: none;
  border-color: var(--color-amber);
  box-shadow: 0 0 0 3px rgba(224, 151, 58, 0.25);
}

.quals {
  display: flex;
  flex-wrap: wrap;
  gap: 0.35rem;
  margin-top: 0.8rem;
}

.qual-chip {
  background: rgba(224, 151, 58, 0.14);
  color: var(--color-amber-dark);
  font-size: 0.76rem;
  font-weight: 600;
  padding: 0.15rem 0.55rem;
  border-radius: 999px;
}

.no-quals {
  font-size: 0.78rem;
  font-style: italic;
  color: var(--color-slate);
}

.issues {
  margin: 0.8rem 0 0;
  font-size: 0.8rem;
  color: var(--color-danger);
  background: rgba(181, 83, 63, 0.08);
  border-radius: 8px;
  padding: 0.45rem 0.7rem;
}

.week-nav {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  margin: 1.1rem 0 0.6rem;
}

.week-title {
  flex: 1;
  text-align: center;
  font-size: 0.95rem;
}

.this-week {
  margin-left: 0.5rem;
  font-size: 0.7rem;
  font-weight: 600;
  color: var(--color-green);
  background: rgba(76, 139, 108, 0.13);
  padding: 0.1rem 0.45rem;
  border-radius: 999px;
}

.nav-button {
  width: 2.2rem;
  height: 2.2rem;
  font-size: 1.2rem;
  line-height: 1;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  background: #fff;
  color: var(--color-ink);
  cursor: pointer;
}

.nav-button:hover,
.today-button:hover {
  border-color: var(--color-amber);
}

.today-button {
  font-size: 0.78rem;
  font-weight: 600;
  padding: 0.5rem 0.7rem;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  background: #fff;
  color: var(--color-ink);
  cursor: pointer;
  white-space: nowrap;
}

.error-banner {
  color: var(--color-danger);
  background: rgba(181, 83, 63, 0.08);
  border: 1px solid rgba(181, 83, 63, 0.25);
  border-radius: 8px;
  padding: 0.6rem 0.9rem;
  font-size: 0.85rem;
}

.days {
  list-style: none;
  margin: 0;
  padding: 0;
  border-top: 1px solid var(--color-line);
  transition: opacity 0.15s ease;
}

.days--loading {
  opacity: 0.5;
}

.day {
  display: grid;
  grid-template-columns: 6.5rem 1fr;
  gap: 0.75rem;
  align-items: start;
  padding: 0.55rem 0.25rem;
  border-bottom: 1px solid var(--color-line);
}

.day--today .day-name {
  color: var(--color-amber-dark);
}

.day-name {
  font-size: 0.82rem;
  font-weight: 600;
}

.day-slots {
  display: flex;
  flex-wrap: wrap;
  gap: 0.35rem;
  min-height: 1.5rem;
  align-items: center;
}

.chip {
  font-size: 0.76rem;
  font-weight: 600;
  padding: 0.15rem 0.55rem;
  border-radius: 999px;
}

.chip small {
  font-weight: 500;
}

.chip--free {
  background: rgba(76, 139, 108, 0.13);
  color: var(--color-green);
}

.chip--weekly {
  background: transparent;
  border: 1px dashed rgba(76, 139, 108, 0.6);
}

.chip--booked {
  background: rgba(224, 151, 58, 0.22);
  color: var(--color-ink);
}

.none {
  color: var(--color-slate);
  opacity: 0.6;
}

.empty-note {
  text-align: center;
  font-style: italic;
  color: var(--color-slate);
  font-size: 0.85rem;
  margin: 0.8rem 0 0;
}

.dialog-footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.4rem 1rem;
  margin-top: 0.9rem;
  font-size: 0.78rem;
  color: var(--color-slate);
}

.legend {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
}

.legend--note {
  font-style: italic;
}

.dot {
  width: 0.65rem;
  height: 0.65rem;
  border-radius: 50%;
}

.dot--free {
  background: var(--color-green);
}

.dot--booked {
  background: var(--color-amber);
}

.profile-link {
  margin-left: auto;
  font-weight: 600;
  color: var(--color-ink);
  text-decoration: none;
  border: 1px solid transparent;
  border-radius: 8px;
  padding: 0.25rem 0.4rem;
}

.profile-link:hover {
  color: var(--color-amber-dark);
}

@media (max-width: 520px) {
  .dialog {
    padding: 1rem;
  }

  .day {
    grid-template-columns: 5rem 1fr;
  }
}
</style>
