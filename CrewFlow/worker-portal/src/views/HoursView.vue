<script setup>
// Working hours: what the company approved (or corrected), per day. Opens on the whole year, month by month,
// so nothing approved is hidden; "Month" shows just one month.
import { ref, computed, watch, onMounted } from 'vue'
import AppShell from '@/components/layout/AppShell.vue'
import { fetchWorkHours } from '@/api/workConfirmations'
import { formatTime } from '@/utils/eventGroups'

const now = new Date()
const mode = ref('year') // 'month' | 'year'
const year = ref(now.getFullYear())
const month = ref(now.getMonth()) // 0-11
const entries = ref([])
const loading = ref(true)
const error = ref('')

const pad = (n) => String(n).padStart(2, '0')
const dayKey = (y, m, d) => `${y}-${pad(m + 1)}-${pad(d)}`

async function load() {
  loading.value = true
  error.value = ''
  try {
    if (mode.value === 'month') {
      const last = new Date(year.value, month.value + 1, 0).getDate()
      entries.value = await fetchWorkHours(dayKey(year.value, month.value, 1), dayKey(year.value, month.value, last))
    } else {
      entries.value = await fetchWorkHours(dayKey(year.value, 0, 1), dayKey(year.value, 11, 31))
    }
  } catch {
    error.value = 'Could not load your working hours.'
  } finally {
    loading.value = false
  }
}

onMounted(load)
watch([mode, year, month], load)

function step(delta) {
  if (mode.value === 'year') {
    year.value += delta
    return
  }
  const d = new Date(year.value, month.value + delta, 1)
  year.value = d.getFullYear()
  month.value = d.getMonth()
}

const monthName = (y, m) => new Date(y, m, 1).toLocaleDateString(undefined, { month: 'long', year: 'numeric' })
const heading = computed(() => (mode.value === 'month' ? monthName(year.value, month.value) : String(year.value)))

function hoursText(hours) {
  const total = Math.round(hours * 60)
  const h = Math.floor(total / 60)
  const m = total % 60
  return h ? (m ? `${h} h ${m} min` : `${h} h`) : `${m} min`
}

const dayLabel = (entry) => {
  const [y, m, d] = entry.work_date.split('-').map(Number)
  return new Date(y, m - 1, d).toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' })
}

const total = computed(() => entries.value.reduce((sum, e) => sum + e.hours_worked, 0))

// Newest month first, each with its own total.
const months = computed(() => {
  const byMonth = new Map()
  for (const entry of entries.value) {
    const key = entry.work_date.slice(0, 7)
    if (!byMonth.has(key)) byMonth.set(key, [])
    byMonth.get(key).push(entry)
  }
  return [...byMonth.entries()]
    .sort(([a], [b]) => (a < b ? 1 : -1))
    .map(([key, list]) => ({
      key,
      label: monthName(Number(key.slice(0, 4)), Number(key.slice(5)) - 1),
      total: list.reduce((s, e) => s + e.hours_worked, 0),
      list: [...list].sort((a, b) => (a.work_date < b.work_date ? 1 : -1)),
    }))
})

const title = (e) => e.event_title || e.shift_title
</script>

<template>
  <AppShell>
    <header class="header">
      <h1 class="title">Working hours</h1>
      <div class="modes">
        <button type="button" class="mode" :class="{ 'mode--on': mode === 'month' }" @click="mode = 'month'">Month</button>
        <button type="button" class="mode" :class="{ 'mode--on': mode === 'year' }" @click="mode = 'year'">All data</button>
      </div>
    </header>

    <div class="stepper">
      <button type="button" class="arrow" aria-label="Previous" @click="step(-1)">‹</button>
      <span class="stepper-label">{{ heading }}</span>
      <button type="button" class="arrow" aria-label="Next" @click="step(1)">›</button>
    </div>

    <div class="total">
      <span class="total-label">{{ mode === 'month' ? 'This month' : `All of ${year}` }}</span>
      <span class="total-value">{{ hoursText(total) }}</span>
    </div>

    <p v-if="loading" class="note">Loading…</p>
    <p v-else-if="error" class="note note--error">{{ error }}</p>
    <p v-else-if="entries.length === 0" class="note">
      No approved hours here yet. Hours show up after the company approved the work confirmation you handed in (Profile → Work documents).
    </p>

    <template v-else>
      <section v-for="m in months" :key="m.key" class="month">
        <div v-if="mode === 'year'" class="month-head">
          <span>{{ m.label }}</span>
          <span>{{ hoursText(m.total) }}</span>
        </div>
        <div v-for="e in m.list" :key="e.assignment_id" class="entry">
          <div class="entry-main">
            <span class="entry-day">{{ dayLabel(e) }}</span>
            <span class="entry-title">{{ title(e) }}</span>
            <span v-if="e.started_at" class="entry-time">
              {{ formatTime(e.started_at) }} – {{ formatTime(e.ended_at) }}<template v-if="e.break_minutes"> · break {{ e.break_minutes }} min</template>
            </span>
          </div>
          <span class="entry-hours">{{ hoursText(e.hours_worked) }}</span>
        </div>
      </section>
    </template>
  </AppShell>
</template>

<style scoped>
.header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.8rem;
  padding: 1.5rem 1.25rem 0.8rem;
}

.title {
  margin: 0;
  font-family: var(--font-display);
  font-size: 1.4rem;
  font-weight: 700;
  color: var(--color-ink);
}

.modes {
  display: flex;
  border: 1px solid var(--color-line);
  border-radius: 999px;
  background: #fff;
  overflow: hidden;
}

.mode {
  border: none;
  background: none;
  padding: 0.35rem 0.8rem;
  font: inherit;
  font-size: 0.78rem;
  font-weight: 600;
  color: var(--color-slate);
  cursor: pointer;
}

.mode--on {
  background: var(--color-amber);
  color: var(--color-ink);
}

.stepper {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin: 0 1.25rem 0.8rem;
}

.stepper-label {
  font-size: 1rem;
  font-weight: 700;
  color: var(--color-ink);
}

.arrow {
  width: 2.2rem;
  height: 2.2rem;
  border: 1px solid var(--color-line);
  border-radius: 50%;
  background: #fff;
  font-size: 1.2rem;
  line-height: 1;
  color: var(--color-slate);
  cursor: pointer;
}

.total {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  margin: 0 1.25rem 1rem;
  padding: 0.8rem 1rem;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 12px;
}

.total-label {
  font-size: 0.8rem;
  color: var(--color-slate);
}

.total-value {
  font-family: var(--font-display);
  font-size: 1.3rem;
  font-weight: 700;
  color: var(--color-ink);
}

.note {
  margin: 0 1.25rem;
  font-size: 0.85rem;
  line-height: 1.5;
  color: var(--color-slate);
}

.note--error {
  color: var(--color-danger);
}

.month {
  margin: 0 1.25rem 1rem;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 12px;
  overflow: hidden;
}

.month-head {
  display: flex;
  justify-content: space-between;
  padding: 0.6rem 1rem;
  background: rgba(74, 90, 106, 0.08);
  font-size: 0.82rem;
  font-weight: 700;
  color: var(--color-ink);
}

.entry {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.8rem;
  padding: 0.7rem 1rem;
  border-top: 1px solid var(--color-line);
}

.month .entry:first-child {
  border-top: none;
}

.entry-main {
  display: flex;
  flex-direction: column;
  gap: 0.1rem;
  min-width: 0;
}

.entry-day {
  font-size: 0.74rem;
  font-weight: 700;
  color: var(--color-amber-dark);
}

.entry-title {
  font-size: 0.88rem;
  font-weight: 600;
  color: var(--color-ink);
}

.entry-time {
  font-size: 0.76rem;
  color: var(--color-slate);
}

.entry-hours {
  flex-shrink: 0;
  font-size: 0.9rem;
  font-weight: 700;
  color: var(--color-ink);
}
</style>
