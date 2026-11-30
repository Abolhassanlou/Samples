<script setup>
import { ref, onMounted, computed } from 'vue'
import { useRoute } from 'vue-router'
import AppShell from '@/components/layout/AppShell.vue'
import MyShiftDetailSheet from '@/components/MyShiftDetailSheet.vue'
import AvailabilityEditor from '@/components/AvailabilityEditor.vue'
import AvailableShiftSheet from '@/components/AvailableShiftSheet.vue'
import { fetchShifts, fetchMyInterests, fetchMyAssignments, expressInterest } from '@/api/shifts'
import { rateLabel } from '@/utils/shiftFormat'
import { openShiftsFor, applyFilter, groupByDay, dayTone, defaultDay } from '@/utils/shiftCalendar'

const myInterests = ref([])
const myAssignments = ref([])
const allShifts = ref([]) // every shift this worker is allowed to see (GET /shifts); "open" is what's left once theirs are taken out
const loading = ref(true)
const loadError = ref('')
const openError = ref('')

// Two sub-views under this tab: the month of shifts, and the worker's own
// recurring weekly availability (see AvailabilityEditor).
// Home links straight to the second one with ?view=availability.
const route = useRoute()
const view = ref(route.query.view === 'availability' ? 'availability' : 'shifts') // 'shifts' | 'availability'

const filter = ref('all') // 'all' | 'confirmed' | 'pending' | 'open'
const today = new Date()
const viewYear = ref(today.getFullYear())
const viewMonth = ref(today.getMonth()) // 0-11

const pickedDate = ref(null) // 'YYYY-MM-DD' | null — a day the worker tapped; otherwise the panel shows defaultDay()
const selectedItem = ref(null) // the item open in the full detail sheet
const selectedAvailable = ref(null) // an open shift opened to apply for
const busyKey = ref(null)
const actionError = ref('')

// The worker's own shifts are the point of this screen — if THEY fail to
// load it says so. The open shifts are an addition: if only those fail the
// calendar still shows the worker's own, with a note saying what's missing.
async function loadAll() {
  loading.value = true
  loadError.value = ''
  openError.value = ''
  const [interests, assignments, shifts] = await Promise.allSettled([
    fetchMyInterests(),
    fetchMyAssignments(),
    fetchShifts(),
  ])

  if (interests.status === 'rejected' || assignments.status === 'rejected') {
    const reason = interests.status === 'rejected' ? interests.reason : assignments.reason
    loadError.value = reason?.response?.data?.message || 'Could not load your shifts. Check your connection and try again.'
  }
  myInterests.value = interests.status === 'fulfilled' ? interests.value : []
  myAssignments.value = assignments.status === 'fulfilled' ? assignments.value : []
  allShifts.value = shifts.status === 'fulfilled' ? shifts.value : []
  if (shifts.status === 'rejected') openError.value = "Open shifts couldn't be loaded — only your own are shown."

  loading.value = false
}

onMounted(loadAll)

// Same merge as the Jobs tab — every interest/assignment tagged with
// its own kind so status labels/actions stay consistent everywhere.
const allMyShifts = computed(() => {
  const fromInterests = myInterests.value.map((i) => ({ kind: 'interest', ...i }))
  const fromAssignments = myAssignments.value.map((a) => ({ kind: 'assignment', ...a }))
  return [...fromAssignments, ...fromInterests]
})

// What the grid shows, in three steps: which shifts are still open to the
// worker, which of those and of theirs the active filter lets through, and
// the result grouped by the LOCAL day each starts on (see
// utils/shiftCalendar.js — this used to slice the UTC date off the ISO
// string, which put a shift starting at 01:00 in the previous day's cell).
const openShifts = computed(() => openShiftsFor(allShifts.value, allMyShifts.value, new Date()))
const visible = computed(() => applyFilter(allMyShifts.value, openShifts.value, filter.value))
const dayMap = computed(() => groupByDay(visible.value.mine, visible.value.open))

const monthLabel = computed(() =>
  new Date(viewYear.value, viewMonth.value, 1).toLocaleDateString(undefined, { month: 'long', year: 'numeric' })
)

const WEEKDAY_LABELS = (() => {
  // Locale-aware Mon–Sun labels, short form.
  const base = new Date(2024, 0, 1) // a Monday
  return Array.from({ length: 7 }, (_, i) => {
    const d = new Date(base)
    d.setDate(base.getDate() + i)
    return d.toLocaleDateString(undefined, { weekday: 'short' })
  })
})()

// A 6x7 grid, Monday-first, padded with the trailing days of the
// previous/next month so every visible row is a complete week.
const calendarDays = computed(() => {
  const firstOfMonth = new Date(viewYear.value, viewMonth.value, 1)
  const startOffset = (firstOfMonth.getDay() + 6) % 7 // Mon=0 ... Sun=6
  const gridStart = new Date(viewYear.value, viewMonth.value, 1 - startOffset)

  // Only as many weeks as the month needs (5 for October 2026, not a fixed 6).
  const daysInMonth = new Date(viewYear.value, viewMonth.value + 1, 0).getDate()
  const weeks = Math.ceil((startOffset + daysInMonth) / 7)

  return Array.from({ length: weeks * 7 }, (_, i) => {
    const d = new Date(gridStart)
    d.setDate(gridStart.getDate() + i)
    const pad = (n) => String(n).padStart(2, '0')
    const key = `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
    return {
      key,
      dayNumber: d.getDate(),
      inCurrentMonth: d.getMonth() === viewMonth.value,
      isToday: key === todayKey(),
      mine: dayMap.value[key]?.mine ?? [],
      open: dayMap.value[key]?.open ?? [],
      tone: dayTone(dayMap.value[key]), // 'confirmed' | 'pending' | 'open' | 'none' — the cell's colour
    }
  })
})

function todayKey() {
  const pad = (n) => String(n).padStart(2, '0')
  return `${today.getFullYear()}-${pad(today.getMonth() + 1)}-${pad(today.getDate())}`
}

function goToPreviousMonth() {
  if (viewMonth.value === 0) {
    viewMonth.value = 11
    viewYear.value -= 1
  } else {
    viewMonth.value -= 1
  }
  pickedDate.value = null
}

function goToNextMonth() {
  if (viewMonth.value === 11) {
    viewMonth.value = 0
    viewYear.value += 1
  } else {
    viewMonth.value += 1
  }
  pickedDate.value = null
}

function selectDay(day) {
  if (day.mine.length + day.open.length === 0) return
  pickedDate.value = day.key
}

// The day whose shifts are listed below the grid. What the worker tapped, if
// it still has anything on it (a filter change or a reload can empty it) —
// otherwise the first day from today on that does, so the panel is filled
// the moment the screen opens rather than waiting for a tap.
const selectedDate = computed(() => {
  const picked = pickedDate.value
  const pickedInfo = picked ? dayMap.value[picked] : null
  if (pickedInfo && pickedInfo.mine.length + pickedInfo.open.length > 0) return picked
  return defaultDay(dayMap.value, viewYear.value, viewMonth.value, todayKey())
})

const selectedDay = computed(() => dayMap.value[selectedDate.value] ?? { mine: [], open: [] })

// For screen readers — the colours and dots mean nothing without sight.
function cellLabel(day) {
  const parts = []
  if (day.mine.length > 0) parts.push(`${day.mine.length} of your shifts (${day.tone === 'confirmed' ? 'confirmed' : 'waiting'})`)
  if (day.open.length > 0) parts.push(`${day.open.length} open`)
  return `${day.dayNumber}${parts.length ? `: ${parts.join(', ')}` : ''}`
}

function selectedDayLabel() {
  if (!selectedDate.value) return ''
  const [y, m, d] = selectedDate.value.split('-').map(Number)
  return new Date(y, m - 1, d).toLocaleDateString(undefined, {
    weekday: 'long',
    month: 'long',
    day: 'numeric',
  })
}

function formatTimeRange(shift) {
  if (!shift?.starts_at) return ''
  const start = new Date(shift.starts_at)
  const end = shift.ends_at ? new Date(shift.ends_at) : null
  const timeFmt = { hour: '2-digit', minute: '2-digit' }
  const startTime = start.toLocaleTimeString(undefined, timeFmt)
  const endTime = end ? end.toLocaleTimeString(undefined, timeFmt) : ''
  return endTime ? `${startTime} – ${endTime}` : startTime
}

function statusDotClass(item) {
  if (item.kind === 'assignment') {
    return item.status === 'confirmed' ? 'dot--confirmed' : 'dot--pending'
  }
  return 'dot--pending'
}

function statusLabel(item) {
  if (item.kind === 'assignment') {
    return item.status === 'confirmed' ? 'Confirmed' : 'Awaiting your confirmation'
  }
  return item.status === 'waitlisted' ? 'Waitlisted' : 'Interest pending'
}

async function handleUpdated() {
  await loadAll()
}

function openAvailable(shift) {
  actionError.value = ''
  selectedAvailable.value = shift
}

// Same request as the Jobs tab's button: the shift then moves from "open" to
// one of the worker's own (pending) on this calendar.
async function handleExpressInterest(shift, positionId = null) {
  busyKey.value = `${shift.id}-${positionId ?? 'none'}`
  actionError.value = ''
  try {
    await expressInterest(shift.id, positionId)
    await loadAll()
    selectedAvailable.value = null
  } catch (error) {
    actionError.value = error.response?.data?.message || 'Could not express interest in this shift.'
  } finally {
    busyKey.value = null
  }
}
</script>

<template>
  <AppShell>
    <header class="header">
      <h1 class="title">Calendar</h1>
    </header>

    <div class="view-switch">
      <button class="view-tab" :class="{ 'view-tab--active': view === 'shifts' }" @click="view = 'shifts'">
        My shifts
      </button>
      <button
        class="view-tab"
        :class="{ 'view-tab--active': view === 'availability' }"
        @click="view = 'availability'"
      >
        My availability
      </button>
    </div>

    <template v-if="view === 'shifts'">
    <p v-if="loading" class="loading-note">Loading…</p>
    <p v-else-if="loadError" class="error-banner" role="alert">{{ loadError }}</p>

    <template v-else>
      <div class="cal-wrap">
        <div class="filter-row">
          <button class="filter-pill" :class="{ 'filter-pill--active': filter === 'all' }" @click="filter = 'all'">
            All
          </button>
          <button
            class="filter-pill"
            :class="{ 'filter-pill--active': filter === 'confirmed' }"
            @click="filter = 'confirmed'"
          >
            Confirmed
          </button>
          <button
            class="filter-pill"
            :class="{ 'filter-pill--active': filter === 'pending' }"
            @click="filter = 'pending'"
          >
            Pending
          </button>
          <button class="filter-pill" :class="{ 'filter-pill--active': filter === 'open' }" @click="filter = 'open'">
            Open
          </button>
        </div>

        <p v-if="openError" class="open-note" role="status">{{ openError }}</p>

        <div class="month-nav">
          <button class="nav-arrow" @click="goToPreviousMonth">‹</button>
          <span class="month-label">{{ monthLabel }}</span>
          <button class="nav-arrow" @click="goToNextMonth">›</button>
        </div>

        <div class="weekday-row">
          <span v-for="label in WEEKDAY_LABELS" :key="label" class="weekday-label">{{ label }}</span>
        </div>

        <div class="calendar-grid">
          <button
            v-for="day in calendarDays"
            :key="day.key"
            class="day-cell"
            :class="[
              `day-cell--${day.tone}`,
              {
                'day-cell--outside': !day.inCurrentMonth,
                'day-cell--today': day.isToday,
                'day-cell--selected': selectedDate === day.key,
                'day-cell--clickable': day.mine.length + day.open.length > 0,
              },
            ]"
            :aria-label="cellLabel(day)"
            :tabindex="day.inCurrentMonth ? 0 : -1"
            @click="selectDay(day)"
          >
            <!-- The worker's own shift fills the number's circle (green confirmed,
                 amber waiting); an open shift is a ring underneath. -->
            <span class="day-number">{{ day.dayNumber }}</span>
            <span class="day-dots">
              <span v-if="day.open.length > 0" class="dot dot--open"></span>
            </span>
          </button>
        </div>

        <ul class="cal-legend">
          <li><span class="legend-swatch legend-swatch--confirmed"></span>Your confirmed shift</li>
          <li><span class="legend-swatch legend-swatch--pending"></span>Waiting on someone</li>
          <li><span class="legend-swatch legend-swatch--open"></span>Open shifts you could take</li>
        </ul>

        <div v-if="selectedDate" class="day-panel">
          <h3 class="day-panel-title">{{ selectedDayLabel() }}</h3>

          <template v-if="selectedDay.mine.length > 0">
            <h4 class="day-group-title">Your shifts</h4>
            <div class="day-shift-list">
              <button
                v-for="item in selectedDay.mine"
                :key="`${item.kind}-${item.id}`"
                class="day-shift-row"
                :class="item.kind === 'assignment' && item.status === 'confirmed' ? 'day-shift-row--confirmed' : 'day-shift-row--pending'"
                @click="selectedItem = item"
              >
                <span class="dot" :class="statusDotClass(item)"></span>
                <span class="day-shift-info">
                  <span class="day-shift-title">{{ item.shift?.title }}</span>
                  <span class="day-shift-time">{{ formatTimeRange(item.shift) }} · {{ statusLabel(item) }}</span>
                </span>
              </button>
            </div>
          </template>

          <template v-if="selectedDay.open.length > 0">
            <h4 class="day-group-title">Open shifts</h4>
            <div class="day-shift-list">
              <button
                v-for="shift in selectedDay.open"
                :key="`open-${shift.id}`"
                class="day-shift-row day-shift-row--open"
                @click="openAvailable(shift)"
              >
                <span class="dot dot--open"></span>
                <span class="day-shift-info">
                  <span class="day-shift-title">{{ shift.title }}</span>
                  <span class="day-shift-time">
                    {{ formatTimeRange(shift) }}<template v-if="rateLabel(shift)"> · {{ rateLabel(shift) }}</template> · Tap to apply
                  </span>
                </span>
              </button>
            </div>
          </template>
        </div>

        <p v-else class="empty-note">
          Nothing {{ filter === 'all' ? 'on' : 'matching this filter in' }} {{ monthLabel }}. Use ‹ › to look at another month.
        </p>
      </div>
    </template>

    <MyShiftDetailSheet :item="selectedItem" @close="selectedItem = null" @updated="handleUpdated" />

    <!-- An open shift tapped in the day panel — the same sheet the Jobs tab opens. -->
    <AvailableShiftSheet
      :shift="selectedAvailable"
      :busy-key="busyKey"
      :error="actionError"
      @close="selectedAvailable = null"
      @interest="handleExpressInterest"
    />
    </template>

    <AvailabilityEditor v-else />
  </AppShell>
</template>

<style scoped>
.header {
  padding: 1.25rem 1.25rem 0.5rem;
}

.title {
  font-family: var(--font-display);
  font-weight: 700;
  font-size: 1.3rem;
  margin: 0;
  color: var(--color-ink);
}

.loading-note {
  padding: 0 1.25rem;
  color: var(--color-slate);
  font-size: 0.9rem;
}

.error-banner {
  margin: 0 1.25rem;
  color: var(--color-danger);
  background: rgba(181, 83, 63, 0.08);
  border: 1px solid rgba(181, 83, 63, 0.25);
  border-radius: 8px;
  padding: 0.75rem 1rem;
  font-size: 0.85rem;
}

.view-switch {
  display: flex;
  gap: 1.25rem;
  padding: 0 1.25rem;
  margin-bottom: 0.9rem;
  border-bottom: 1px solid var(--color-line);
}

.view-tab {
  background: none;
  border: none;
  border-bottom: 2px solid transparent;
  padding: 0.4rem 0 0.55rem;
  margin-bottom: -1px;
  font-size: 0.88rem;
  font-weight: 600;
  color: var(--color-slate);
  cursor: pointer;
}

.view-tab--active {
  color: var(--color-ink);
  border-bottom-color: var(--color-amber);
}

.filter-row {
  display: flex;
  gap: 0.5rem;
  padding: 0 1.25rem 0.75rem;
}

.filter-pill {
  font-size: 0.78rem;
  font-weight: 600;
  padding: 0.4rem 0.9rem;
  color: var(--color-slate);
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 999px;
  cursor: pointer;
}

.filter-pill--active {
  color: var(--color-ink);
  background: rgba(224, 151, 58, 0.18);
  border-color: var(--color-amber);
}

.month-nav {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 1.25rem;
  padding: 0.25rem 1.25rem 0.75rem;
}

.month-label {
  font-family: var(--font-display);
  font-weight: 700;
  font-size: 1rem;
  min-width: 11ch;
  text-align: center;
}

.nav-arrow {
  width: 32px;
  height: 32px;
  border-radius: 50%;
  border: 1px solid var(--color-line);
  background: #fff;
  font-size: 1.1rem;
  color: var(--color-ink);
  cursor: pointer;
}

.weekday-row {
  display: grid;
  grid-template-columns: repeat(7, 1fr);
  padding: 0 1.25rem;
  margin-bottom: 0.3rem;
}

.weekday-label {
  text-align: center;
  font-size: 0.7rem;
  font-weight: 600;
  color: var(--color-slate);
  text-transform: uppercase;
}

.calendar-grid {
  display: grid;
  grid-template-columns: repeat(7, 1fr);
  gap: 0.25rem;
  padding: 0 1.25rem;
  margin-bottom: 1rem;
}

/* A phone-sized column however wide the window is. The grid used to spread
   across the whole page with a square cell per column, so on a desktop each
   cell was ~250px; capping the width keeps every cell ~50px — compact, like a
   calendar app, with the day's shifts listed right below. */
.cal-wrap {
  max-width: 24rem;
  margin: 0 auto;
}

.day-cell {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: flex-start;
  gap: 2px;
  height: 3.1rem;
  padding: 0.1rem 0 0;
  background: none;
  border: none;
  cursor: default;
}

.day-cell--clickable {
  cursor: pointer;
}

/* Days of other months aren't drawn — they take their place in the grid and nothing more. */
.day-cell--outside {
  visibility: hidden;
  pointer-events: none;
}

.day-number {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 2rem;
  height: 2rem;
  border-radius: 50%;
  font-size: 0.85rem;
  font-weight: 600;
  color: var(--color-ink);
}

/* The colour of a day: a confirmed shift of the worker's fills the circle
   green, any other shift of theirs (waiting on someone) amber. A day with only
   open shifts isn't filled — nothing has been decided for them — it just has
   the ring underneath. */
.day-cell--confirmed .day-number {
  color: #fff;
  background: var(--color-green);
}

.day-cell--pending .day-number {
  color: var(--color-ink);
  background: var(--color-amber);
}

/* Today is a thin ring and the picked day a thick one, so neither hides the fill. */
.day-cell--today .day-number {
  box-shadow: inset 0 0 0 1.5px var(--color-amber-dark);
  font-weight: 800;
}

.day-cell--selected .day-number {
  box-shadow: 0 0 0 2px var(--color-ink);
}

.day-cell--today.day-cell--selected .day-number {
  box-shadow: inset 0 0 0 1.5px var(--color-amber-dark), 0 0 0 2px var(--color-ink);
}

.day-dots {
  display: flex;
  align-items: center;
  height: 6px;
}

.dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: var(--color-slate);
  flex-shrink: 0;
}

.dot--confirmed {
  background: var(--color-green);
}

.dot--pending {
  background: var(--color-amber);
}

/* An open shift: a ring, so "available" reads differently from "mine". */
.dot--open {
  box-sizing: border-box;
  background: transparent;
  border: 1.5px solid var(--color-slate);
}

.open-note {
  margin: 0 1.25rem 0.6rem;
  font-size: 0.78rem;
  color: var(--color-slate);
  font-style: italic;
}

.cal-legend {
  display: flex;
  flex-wrap: wrap;
  gap: 0.35rem 1rem;
  list-style: none;
  padding: 0 1.25rem;
  margin: 0 0 1rem;
  font-size: 0.74rem;
  color: var(--color-slate);
}

.cal-legend li {
  display: flex;
  align-items: center;
  gap: 0.35rem;
}

.legend-swatch {
  box-sizing: border-box;
  width: 12px;
  height: 12px;
  border-radius: 3px;
}

.legend-swatch--confirmed {
  background: rgba(76, 139, 108, 0.35);
  border: 1px solid rgba(76, 139, 108, 0.9);
}

.legend-swatch--pending {
  background: rgba(224, 151, 58, 0.35);
  border: 1px solid rgba(224, 151, 58, 0.9);
}

.legend-swatch--open {
  background: #fff;
  border: 1.5px solid var(--color-slate);
  border-radius: 50%;
}

.day-group-title {
  margin: 0.9rem 0 0.4rem;
  font-size: 0.74rem;
  font-weight: 700;
  letter-spacing: 0.03em;
  text-transform: uppercase;
  color: var(--color-slate);
}

.day-panel {
  padding: 0 1.25rem 1.5rem;
}

.day-panel-title {
  font-family: var(--font-display);
  font-size: 0.95rem;
  font-weight: 700;
  margin: 0 0 0.6rem;
}

.day-shift-list {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.day-shift-row {
  display: flex;
  align-items: center;
  gap: 0.6rem;
  width: 100%;
  text-align: left;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 10px;
  padding: 0.7rem 0.85rem;
  font-family: inherit;
  cursor: pointer;
}

.day-shift-row--confirmed {
  border-left: 4px solid var(--color-green);
}

.day-shift-row--pending {
  border-left: 4px solid var(--color-amber);
}

.day-shift-row--open {
  border-left: 4px solid var(--color-slate);
}

.day-shift-row .dot {
  width: 8px;
  height: 8px;
}

.day-shift-info {
  display: flex;
  flex-direction: column;
  gap: 0.1rem;
}

.day-shift-title {
  font-size: 0.85rem;
  font-weight: 700;
  color: var(--color-ink);
}

.day-shift-time {
  font-size: 0.76rem;
  color: var(--color-slate);
}

.empty-note {
  padding: 0 1.25rem 1.5rem;
  color: var(--color-slate);
  font-style: italic;
  font-size: 0.85rem;
}
</style>
