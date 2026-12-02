<script setup>
import { ref, onMounted, onBeforeUnmount, computed, watch } from 'vue'
import { useAuthStore } from '@/stores/auth'
import { fetchCompanyProfile, fetchCompanyLogoUrl } from '@/api/company'
import AppShell from '@/components/layout/AppShell.vue'
import MyShiftDetailSheet from '@/components/MyShiftDetailSheet.vue'
import AvailableShiftSheet from '@/components/AvailableShiftSheet.vue'
import EventCard from '@/components/EventCard.vue'
import EventGroupSheet from '@/components/EventGroupSheet.vue'
import EventDaysPage from '@/components/EventDaysPage.vue'
import DayCard from '@/components/DayCard.vue'
import CancelRequestSheet from '@/components/CancelRequestSheet.vue'
import { groupByEvent, splitByDay, eventDates, localDayKey, isShiftOver } from '@/utils/eventGroups'
import { formatDateRange, rateLabel } from '@/utils/shiftFormat'
import {
  fetchShifts,
  fetchMyInterests,
  fetchMyAssignments,
  expressInterest,
  withdrawInterest,
  confirmAssignment,
} from '@/api/shifts'

const auth = useAuthStore()

// The greeting at the top: the worker's name and their company (name and logo).
const workerName = computed(() => auth.user?.name || '')
const companyName = ref(auth.companyCode || '')
const logoUrl = ref(null)
const companyInitial = computed(() => (companyName.value || '?').trim().charAt(0).toUpperCase())

async function loadCompany() {
  try {
    const profile = await fetchCompanyProfile()
    if (profile?.display_name) companyName.value = profile.display_name
    if (profile?.logo_url) logoUrl.value = await fetchCompanyLogoUrl()
  } catch {
    // Branding is decoration: the page works without it.
  }
}

onBeforeUnmount(() => {
  if (logoUrl.value) URL.revokeObjectURL(logoUrl.value)
})

const shifts = ref([])
const myInterests = ref([])
const myAssignments = ref([])
const loading = ref(true)
const actionError = ref('')

// Which shift's position-picker is currently open (for shifts with
// positions, the worker has to say which role before expressing
// interest — see the field-grid of buttons rendered per position).
const busyKey = ref(null)

// Only ever holds a "my shift" item (kind: interest|assignment) — the
// shared MyShiftDetailSheet handles withdraw/confirm/cancel itself.
const selectedMyShift = ref(null)

// A SEPARATE overlay, specific to Jobs — browsing an available shift
// (kind: available) has its own express-interest actions the shared
// sheet doesn't need to know about.
const selectedAvailableShift = ref(null)

// Confirming a day straight from "My shifts" (no need to open it first).
const confirmError = ref('')

async function handleConfirm(item) {
  busyKey.value = `confirm-${item.id}`
  confirmError.value = ''
  try {
    await confirmAssignment(item.id)
    await loadAll(true)
  } catch (error) {
    confirmError.value = error.response?.data?.message || 'Could not confirm. Please try again.'
  } finally {
    busyKey.value = null
  }
}

async function handleConfirmAll(items, eventId) {
  busyKey.value = `confirm-all-${eventId}`
  confirmError.value = ''
  let failed = 0
  for (const item of items) {
    try {
      await confirmAssignment(item.id)
    } catch {
      failed += 1
    }
  }
  try {
    await loadAll(true)
  } finally {
    if (failed) confirmError.value = `${failed} of ${items.length} days could not be confirmed. Please try again.`
    busyKey.value = null
  }
}

// Taking an interest back — possible until the company has answered it (after that it is an
// assignment, which can only be called off with a request and a reason).
async function handleWithdraw(item) {
  busyKey.value = `withdraw-${item.id}`
  confirmError.value = ''
  try {
    await withdrawInterest(item.shift_id)
    await loadAll(true)
  } catch (error) {
    confirmError.value = error.response?.data?.message || 'Could not withdraw. Please try again.'
  } finally {
    busyKey.value = null
  }
}

async function handleWithdrawAll(items, key) {
  busyKey.value = `withdraw-all-${key}`
  confirmError.value = ''
  let failed = 0
  for (const item of items) {
    try {
      await withdrawInterest(item.shift_id)
    } catch {
      failed += 1
    }
  }
  try {
    await loadAll(true)
  } finally {
    if (failed) confirmError.value = `${failed} of ${items.length} could not be withdrawn. Please try again.`
    busyKey.value = null
  }
}

function withdrawCard(items, key) {
  if (items.length === 1) handleWithdraw(items[0])
  else handleWithdrawAll(items, key)
}

// "I can't come" on a confirmed shift: the form with the reasons, then a request to the company.
const cancelItem = ref(null)

function handleCancelSent() {
  cancelItem.value = null
  loadAll(true)
}

// quiet = refresh the lists without the page flashing "Loading…" (after a confirm).
async function loadAll(quiet = false) {
  if (quiet !== true) loading.value = true
  actionError.value = ''
  try {
    const [s, interests, assignments] = await Promise.all([
      fetchShifts(),
      fetchMyInterests(),
      fetchMyAssignments(),
    ])
    shifts.value = s
    myInterests.value = interests
    myAssignments.value = assignments
  } catch (error) {
    actionError.value = error.response?.data?.message || 'Could not load jobs. Check your connection and try again.'
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  loadAll()
  loadCompany()
})

// A shift the worker already has an interest or assignment on (for any
// position, or the shift as a whole) shouldn't also show up as
// "available" — it moves to "My shifts" instead.
const committedShiftIds = computed(() => {
  const ids = new Set()
  for (const i of myInterests.value) ids.add(i.shift_id)
  for (const a of myAssignments.value) ids.add(a.shift_id)
  return ids
})

// Old work is not shown: a shift that is over can no longer be applied for, and an old interest or
// unconfirmed assignment means nothing any more. What stays is what the worker really worked —
// an assignment they confirmed.
const isOver = (shift) => isShiftOver(shift)

const availableShifts = computed(() => shifts.value.filter((s) => !committedShiftIds.value.has(s.id) && !isOver(s)))

// "My shifts" — interests and assignments merged into one list, most
// recent first, each tagged with its own kind so the template knows
// which actions/status labels apply.
const myShifts = computed(() => {
  const fromInterests = myInterests.value.map((i) => ({ kind: 'interest', ...i }))
  const fromAssignments = myAssignments.value.map((a) => ({ kind: 'assignment', ...a }))
  return [...fromAssignments, ...fromInterests]
    .filter((item) => !isOver(item.shift) || (item.kind === 'assignment' && item.status === 'confirmed'))
    .sort((a, b) => {
      const aDate = a.shift?.starts_at || ''
      const bDate = b.shift?.starts_at || ''
      return aDate.localeCompare(bDate)
    })
})

// Shifts of an event show as ONE card for the event; a shift without an event stays a card
// of its own (spread into the same list so the template reads it like before).
const flat = (g) => (g.type === 'single' ? { ...g.entry, type: 'single', key: g.key } : g)
const availableItems = computed(() => groupByEvent(availableShifts.value).map(flat))
const myItems = computed(() => groupByEvent(myShifts.value, (i) => i.shift).map(flat))

// The event that is open, looked up again from the live lists so what is on screen stays
// right after an interest is expressed or a shift is confirmed.
//   openEvent — the event; a multi-day event shows its days as cards on a page of their own.
//   openDayKey — the day opened from that page (a one-day event opens its day straight away).
const openEvent = ref(null) // { mode: 'available' | 'mine', key }
const openDayKey = ref(null)
const openDirect = ref(false) // a day opened straight from the list (no page of days behind it)
const openMode = computed(() => openEvent.value?.mode || 'available')
// (looked up in the filtered list: an event opened from "Confirmed jobs" holds only its confirmed days)
const openGroup = computed(() => {
  if (!openEvent.value) return null
  const mine = openEvent.value.mode === 'mine'
  return filteredItems.value.find((g) => g.key === openEvent.value.key && g.mine === mine && g.type === 'event') || null
})
const openDays = computed(() => (openGroup.value ? splitByDay([openGroup.value], (e) => (openMode.value === 'mine' ? e.shift : e)) : []))
const openDayGroup = computed(() => openDays.value.find((d) => d.key === openDayKey.value) || null)

function openCard(item) {
  openEvent.value = { mode: item.mine ? 'mine' : 'available', key: item.key }
  // One day: nothing to choose from, so its details open at once.
  openDayKey.value = item.dayCount === 1 ? `${item.key}-${localDayKey(item.first)}` : null
}

// A day's card in the flat lists opens that day at once.
function openDayDirect(day) {
  openEvent.value = { mode: 'mine', key: day.eventKey }
  openDayKey.value = day.key
  openDirect.value = true
}

function closeDay() {
  openDayKey.value = null
  // A one-day event, or a day opened straight from the list, has no page of days to go back to.
  if (openDirect.value || openGroup.value?.dayCount === 1) {
    openEvent.value = null
    openDirect.value = false
  }
}

// An event that is gone (filled, or its interest just moved to "mine") closes what was showing it.
watch(openGroup, (group) => {
  if (!group) {
    openEvent.value = null
    openDayKey.value = null
    openDirect.value = false
  }
})

// The Confirm button on a day's card: one shift straight away, several as a batch.
function confirmCard(items, key) {
  if (items.length === 1) handleConfirm(items[0])
  else handleConfirmAll(items, key)
}

// ── One list: my jobs and open jobs together, narrowed by search and the filter menu ──
const query = ref('')
const filter = ref('express') // the page opens on what can be applied for
const menuOpen = ref(false)

const FILTERS = [
  { key: 'all', label: 'All jobs', hint: 'Everything' },
  { key: 'express', label: 'Express interest jobs', hint: 'From today on, open to apply for' },
  { key: 'mine', label: 'My jobs', hint: 'Jobs I have already worked' },
  { key: 'confirmed', label: 'Confirmed jobs', hint: 'Confirmed — I still have to do them' },
  { key: 'unconfirmed', label: 'Unconfirmed jobs', hint: 'I applied, not confirmed yet' },
]
const filterLabel = computed(() => FILTERS.find((f) => f.key === filter.value)?.label || '')

function pickFilter(key) {
  filter.value = key
  menuOpen.value = false
}

const shiftOf = (entry) => entry.shift || entry
const entriesOf = (item) => (item.type === 'event' ? item.entries : [item])
const startOf = (item) => (item.type === 'event' ? item.first : shiftOf(item).starts_at || '')

// What a job holds, entry by entry: work already done (confirmed, and over), confirmed work still
// to do, and what is not confirmed yet (an interest, or an assignment waiting for my answer).
const isOverShift = (shift) => isShiftOver(shift)
const isConfirmed = (e) => e.kind === 'assignment' && e.status === 'confirmed'
const isDone = (e) => isConfirmed(e) && isOverShift(shiftOf(e))
const isToDo = (e) => isConfirmed(e) && !isOverShift(shiftOf(e))
const isUnconfirmed = (e) => e.kind === 'interest' || (e.kind === 'assignment' && e.status !== 'confirmed')

const allItems = computed(() =>
  [...myItems.value.map((i) => ({ ...i, mine: true })), ...availableItems.value.map((i) => ({ ...i, mine: false }))].sort(
    (a, b) => startOf(a).localeCompare(startOf(b)),
  ),
)

// Does one day / shift of a job belong under the chosen filter?
function entryMatches(entry, mine) {
  switch (filter.value) {
    case 'express':
      return !mine
    case 'mine':
      return mine && isDone(entry)
    case 'confirmed':
      return mine && isToDo(entry)
    case 'unconfirmed':
      return mine && isUnconfirmed(entry)
    default:
      return true
  }
}

// A job under a filter holds only the days that belong there: opened from "Confirmed jobs" it lists its
// confirmed days, not the ones still waiting for an answer. Its dates and counts follow.
function narrowed(item) {
  if (filter.value === 'all') return item
  const entries = entriesOf(item).filter((entry) => entryMatches(entry, item.mine))
  if (entries.length === 0) return null
  if (item.type !== 'event' || entries.length === item.entries.length) return item
  return { ...flat(groupByEvent(entries, shiftOf)[0]), mine: item.mine }
}

const filteredItems = computed(() => allItems.value.map(narrowed).filter(Boolean))

// The worker's own lists (my jobs, confirmed, unconfirmed) show every day as a card of its own, in
// date order — not one stacked card per event. "All" and "Express interest" keep one card per event.
const FLAT_FILTERS = ['mine', 'confirmed', 'unconfirmed']
const flatMode = computed(() => FLAT_FILTERS.includes(filter.value))

const listItems = computed(() => {
  if (!flatMode.value) return filteredItems.value
  return filteredItems.value
    .flatMap((item) => (item.type === 'event' ? splitByDay([item], shiftOf).map((day) => ({ ...flat(day), mine: item.mine })) : [item]))
    .sort((a, b) => startOf(a).localeCompare(startOf(b)))
})

// Every word typed has to be found somewhere in the job: its name, place, group or role, or its dates.
function searchText(item) {
  const entries = entriesOf(item)
  const parts = [item.type === 'event' ? item.title : shiftOf(item).title, item.type === 'event' ? item.location : shiftOf(item).location_address]
  for (const entry of entries) {
    parts.push(shiftOf(entry).title, entry.role_name)
  }
  parts.push(item.type === 'event' ? eventDates(item) : formatDateRange(shiftOf(item)))
  return parts.filter(Boolean).join(' ').toLowerCase()
}

const visibleItems = computed(() => {
  const words = query.value.toLowerCase().split(/\s+/).filter(Boolean)
  return listItems.value.filter((item) => words.length === 0 || words.every((w) => searchText(item).includes(w)))
})

const emptyText = computed(() => {
  if (query.value.trim()) return `No jobs match “${query.value.trim()}”.`
  return (
    {
      express: 'No open jobs right now — check back later.',
      mine: "You haven't worked a job yet.",
      confirmed: 'No confirmed jobs waiting for you.',
      unconfirmed: 'Nothing is waiting for a confirmation.',
    }[filter.value] || 'No jobs right now — check back later.'
  )
})

function statusLabel(item) {
  if (item.kind === 'assignment') {
    return item.status === 'confirmed' ? 'Confirmed' : 'Awaiting your confirmation'
  }
  return item.status === 'waitlisted' ? 'Waitlisted' : 'Interest pending'
}

function statusClass(item) {
  if (item.kind === 'assignment') {
    return item.status === 'confirmed' ? 'status-badge--confirmed' : 'status-badge--pending'
  }
  return item.status === 'waitlisted' ? 'status-badge--waitlisted' : 'status-badge--pending'
}

/** One tap for every plain shift of an event (those with roles are chosen one by one). */
async function handleInterestAll(eventShifts, eventId) {
  busyKey.value = `all-${eventId}`
  actionError.value = ''
  let failed = 0
  let firstMessage = ''

  for (const shift of eventShifts) {
    try {
      await expressInterest(shift.id, null)
    } catch (error) {
      failed += 1
      firstMessage ||= error.response?.data?.message || ''
    }
  }

  try {
    await loadAll()
  } finally {
    if (failed > 0) {
      actionError.value = `${failed} of ${eventShifts.length} could not be applied for${firstMessage ? ` — ${firstMessage}` : '.'}`
    }
    busyKey.value = null
  }
}

async function handleExpressInterest(shift, positionId = null) {
  const key = `${shift.id}-${positionId ?? 'none'}`
  busyKey.value = key
  actionError.value = ''
  try {
    await expressInterest(shift.id, positionId)
    await loadAll()
    selectedAvailableShift.value = null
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
      <div class="welcome">
        <p class="welcome-hello">Welcome back!</p>
        <h1 class="title">{{ workerName }}</h1>
        <p v-if="companyName" class="welcome-company">{{ companyName }}</p>
      </div>
      <div class="company-badge" aria-hidden="true">
        <img v-if="logoUrl" :src="logoUrl" alt="" class="company-logo" />
        <span v-else class="company-initial">{{ companyInitial }}</span>
      </div>
    </header>

    <!-- Search and a filter menu: one list, narrowed down by what the worker wants to see. -->
    <div class="toolbar">
      <label class="search">
        <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
          <circle cx="11" cy="11" r="6.5" />
          <path d="M16 16l4 4" stroke-linecap="round" />
        </svg>
        <input v-model="query" type="search" class="search-input" placeholder="Search jobs…" aria-label="Search jobs" />
      </label>

      <div class="filter-wrap">
        <button
          class="filter-button"
          :class="{ 'filter-button--on': filter !== 'all' }"
          aria-haspopup="menu"
          :aria-expanded="menuOpen"
          :aria-label="`Filter: ${filterLabel}`"
          @click="menuOpen = !menuOpen"
        >
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
            <path d="M4 7h16M7 12h10M10 17h4" stroke-linecap="round" />
          </svg>
        </button>

        <template v-if="menuOpen">
          <button class="menu-backdrop" tabindex="-1" aria-hidden="true" @click="menuOpen = false" />
          <div class="filter-menu" role="menu" @keydown.esc="menuOpen = false">
            <p class="filter-heading">Filter</p>
            <button
              v-for="option in FILTERS"
              :key="option.key"
              class="filter-item"
              :class="{ 'filter-item--active': filter === option.key }"
              role="menuitemradio"
              :aria-checked="filter === option.key"
              @click="pickFilter(option.key)"
            >
              <span class="filter-text">
                {{ option.label }}
                <span class="filter-hint">{{ option.hint }}</span>
              </span>
              <svg v-if="filter === option.key" class="filter-check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true">
                <path d="M5 12.5l4.5 4.5L19 7.5" stroke-linecap="round" stroke-linejoin="round" />
              </svg>
            </button>
          </div>
        </template>
      </div>
    </div>

    <p v-if="filter !== 'all'" class="filter-note">
      Showing: <strong>{{ filterLabel }}</strong>
    </p>

    <p v-if="loading" class="loading-note">Loading…</p>
    <p v-else-if="actionError" class="error-banner" role="alert">{{ actionError }}</p>

    <template v-else>
      <section class="section">
        <p v-if="confirmError" class="error-banner error-banner--inline" role="alert">{{ confirmError }}</p>
        <div v-if="visibleItems.length > 0" class="shift-list">
          <template v-for="item in visibleItems" :key="(item.mine ? 'm-' : 'a-') + item.key">
          <DayCard
            v-if="flatMode && item.type === 'event'"
            :day="item"
            mode="mine"
            :busy-key="busyKey"
            @open="openDayDirect"
            @confirm="confirmCard"
            @withdraw="withdrawCard"
            @cancel="cancelItem = $event"
          />
          <EventCard
            v-else-if="item.type === 'event'"
            :group="item"
            :mode="item.mine ? 'mine' : 'available'"
            @open="openCard(item)"
          />
          <button
            v-else-if="item.mine"
            class="shift-card"
            :class="{ 'shift-card--changed': item.change_note }"
            @click="selectedMyShift = item"
          >
            <div class="shift-card-top">
              <span class="shift-title">{{ item.shift?.title }}</span>
              <span class="status-badge" :class="statusClass(item)">{{ statusLabel(item) }}</span>
            </div>
            <p v-if="item.change_note" class="change-note">⚠ Updated — {{ item.change_note }}</p>
            <p class="shift-meta">{{ formatDateRange(item.shift) }}</p>
            <p v-if="item.shift?.location_address" class="shift-meta">{{ item.shift.location_address }}</p>
            <p v-if="item.role_name" class="shift-meta">Role: {{ item.role_name }}</p>
            <p v-if="item.qualification_warning" class="qualification-warning">
              Note: you may not fully meet this shift's usual requirements.
            </p>
            <span class="tap-hint">Tap for full details</span>
          </button>
          <div v-else class="shift-card shift-card--available">
            <button class="shift-card-tap" @click="selectedAvailableShift = item">
              <div class="shift-card-top">
                <span class="shift-title">{{ item.title }}</span>
                <span v-if="rateLabel(item)" class="rate-badge">{{ rateLabel(item) }}</span>
              </div>
              <p class="shift-meta">{{ formatDateRange(item) }}</p>
              <p v-if="item.location_address" class="shift-meta">{{ item.location_address }}</p>
              <span class="tap-hint">Tap for full details</span>
            </button>

            <!-- Shift with specific roles: one interest button per position -->
            <div v-if="item.positions?.length > 0" class="position-list">
              <div v-for="position in item.positions" :key="position.id" class="position-row">
                <span class="position-name">
                  {{ position.role_name }}
                  <span class="position-count">({{ position.confirmed_count }}/{{ position.quantity_needed }})</span>
                </span>
                <button
                  class="interest-button"
                  :disabled="busyKey === `${item.id}-${position.id}`"
                  @click="handleExpressInterest(item, position.id)"
                >
                  {{ busyKey === `${item.id}-${position.id}` ? 'Applying…' : 'Express interest' }}
                </button>
              </div>
            </div>

            <!-- Plain shift, no specific roles -->
            <div v-else class="shift-actions">
              <span class="position-count">{{ item.confirmed_count }}/{{ item.quantity_needed }} filled</span>
              <button
                class="interest-button"
                :disabled="busyKey === `${item.id}-none`"
                @click="handleExpressInterest(item)"
              >
                {{ busyKey === `${item.id}-none` ? 'Applying…' : 'Express interest' }}
              </button>
            </div>
          </div>
          </template>
        </div>
        <p v-else class="empty-note">{{ emptyText }}</p>
      </section>
    </template>

    <!-- A multi-day event opened from its card: its days as cards on a page of their own. -->
    <EventDaysPage
      v-if="openGroup && openGroup.dayCount > 1 && !openDirect"
      :group="openGroup"
      :days="openDays"
      :mode="openMode"
      :busy-key="busyKey"
      :error="actionError || confirmError"
      :filter-label="filter === 'all' ? '' : filterLabel"
      @close="openEvent = null"
      @open-day="openDayKey = $event.key"
      @confirm="confirmCard"
      @confirm-all="handleConfirmAll"
      @interest-all="handleInterestAll"
      @withdraw="withdrawCard"
      @cancel="cancelItem = $event"
    />

    <!-- One day opened: its shifts, and where the worker applies. -->
    <EventGroupSheet
      :group="openDayGroup"
      :mode="openMode"
      :busy-key="busyKey"
      :error="actionError || confirmError"
      @close="closeDay"
      @interest="handleExpressInterest"
      @interest-all="handleInterestAll"
      @open-item="selectedMyShift = $event"
      @confirm="handleConfirm"
      @withdraw="handleWithdraw"
      @cancel="cancelItem = $event"
    />

    <CancelRequestSheet :item="cancelItem" @close="cancelItem = null" @sent="handleCancelSent" />

    <MyShiftDetailSheet
      :item="selectedMyShift"
      @close="selectedMyShift = null"
      @updated="loadAll(true)"
    />

    <!-- Available-shift detail — express interest only (no withdraw/confirm/
         cancel). The same sheet the Calendar tab opens. -->
    <AvailableShiftSheet
      :shift="selectedAvailableShift"
      :busy-key="busyKey"
      :error="actionError"
      @close="selectedAvailableShift = null"
      @interest="handleExpressInterest"
    />
  </AppShell>
</template>

<style scoped>
.header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 1rem;
  padding: 1.25rem 1.25rem 0.75rem;
}

.welcome {
  min-width: 0;
}

.welcome-hello {
  margin: 0;
  font-size: 0.9rem;
  color: var(--color-slate);
}

.welcome-company {
  margin: 0.1rem 0 0;
  font-size: 0.82rem;
  color: var(--color-slate);
}

.company-badge {
  width: 3.5rem;
  height: 3.5rem;
  flex-shrink: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  overflow: hidden;
  border-radius: 50%;
  background: #fff;
  border: 1px solid var(--color-line);
}

.company-logo {
  width: 100%;
  height: 100%;
  object-fit: contain;
}

.company-initial {
  font-family: var(--font-display);
  font-size: 1.4rem;
  font-weight: 700;
  color: var(--color-amber-dark);
}

.title {
  font-family: var(--font-display);
  font-weight: 700;
  font-size: 1.3rem;
  margin: 0;
  color: var(--color-ink);
}

.toolbar {
  position: sticky;
  top: 0;
  z-index: 20;
  display: flex;
  align-items: center;
  gap: 0.6rem;
  padding: 0.35rem 1.25rem 0.75rem;
  background: var(--color-paper);
}

.search {
  flex: 1;
  min-width: 0;
  display: flex;
  align-items: center;
  gap: 0.5rem;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 12px;
  padding: 0 0.8rem;
}

.search:focus-within {
  border-color: var(--color-amber);
}

.search-icon {
  width: 1.15rem;
  height: 1.15rem;
  flex-shrink: 0;
  color: var(--color-slate);
}

.search-input {
  flex: 1;
  min-width: 0;
  border: none;
  outline: none;
  background: none;
  font-family: inherit;
  font-size: 1rem; /* 16px: phones do not zoom into the field */
  padding: 0.7rem 0;
  color: var(--color-ink);
}

.filter-wrap {
  position: relative;
  flex-shrink: 0;
}

.filter-button {
  width: 2.75rem;
  height: 2.75rem;
  display: flex;
  align-items: center;
  justify-content: center;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 12px;
  color: var(--color-ink);
  cursor: pointer;
}

.filter-button svg {
  width: 1.3rem;
  height: 1.3rem;
}

.filter-button--on {
  background: var(--color-amber);
  border-color: var(--color-amber);
}

.menu-backdrop {
  position: fixed;
  inset: 0;
  z-index: 30;
  background: transparent;
  border: none;
  cursor: default;
}

.filter-menu {
  position: absolute;
  top: calc(100% + 0.4rem);
  right: 0;
  z-index: 31;
  min-width: 15.5rem;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 12px;
  box-shadow: 0 10px 28px rgba(28, 37, 48, 0.16);
  overflow: hidden;
}

.filter-heading {
  margin: 0;
  padding: 0.8rem 1rem 0.5rem;
  font-size: 0.72rem;
  font-weight: 700;
  letter-spacing: 0.1em;
  text-transform: uppercase;
  color: var(--color-slate);
}

.filter-item {
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  padding: 0.85rem 1rem;
  background: none;
  border: none;
  font-family: inherit;
  font-size: 0.95rem;
  text-align: left;
  color: var(--color-ink);
  cursor: pointer;
}

.filter-item:hover {
  background: var(--color-paper);
}

.filter-item--active {
  font-weight: 700;
  color: var(--color-amber-dark);
  background: rgba(224, 151, 58, 0.12);
}

.filter-text {
  display: flex;
  flex-direction: column;
  gap: 0.1rem;
}

.filter-hint {
  font-size: 0.74rem;
  font-weight: 400;
  color: var(--color-slate);
}

.filter-check {
  width: 1.1rem;
  height: 1.1rem;
  flex-shrink: 0;
}

.filter-note {
  margin: 0 1.25rem 0.5rem;
  font-size: 0.8rem;
  color: var(--color-slate);
}

.filter-note strong {
  color: var(--color-amber-dark);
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

.section {
  padding: 0.5rem 1.25rem 1.5rem;
}

.error-banner--inline {
  margin: 0 0 0.75rem;
}

.section-title {
  font-family: var(--font-display);
  font-size: 1rem;
  font-weight: 700;
  margin: 0 0 0.75rem;
}

.shift-list {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}

.shift-card {
  display: block;
  width: 100%;
  text-align: left;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 12px;
  padding: 0.9rem 1rem;
  font-family: inherit;
  cursor: pointer;
}

.shift-card--available {
  padding: 0;
}

.shift-card-tap {
  display: block;
  width: 100%;
  text-align: left;
  background: none;
  border: none;
  padding: 0.9rem 1rem;
  font-family: inherit;
  cursor: pointer;
}

.shift-card-top {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 0.6rem;
  margin-bottom: 0.35rem;
}

.shift-title {
  font-weight: 700;
  font-size: 0.92rem;
  color: var(--color-ink);
}

.shift-meta {
  font-size: 0.82rem;
  color: var(--color-slate);
  margin: 0.15rem 0;
}

.tap-hint {
  display: block;
  font-size: 0.72rem;
  color: var(--color-amber-dark);
  margin-top: 0.4rem;
  font-weight: 600;
}

.rate-badge {
  font-size: 0.75rem;
  font-weight: 700;
  color: var(--color-green);
  white-space: nowrap;
  flex-shrink: 0;
}

.status-badge {
  display: inline-block;
  font-size: 0.7rem;
  font-weight: 600;
  padding: 0.15rem 0.55rem;
  border-radius: 999px;
  background: rgba(74, 90, 106, 0.12);
  color: var(--color-slate);
  white-space: nowrap;
  flex-shrink: 0;
}

.status-badge--confirmed {
  background: rgba(76, 139, 108, 0.15);
  color: var(--color-green);
}

.status-badge--pending {
  background: rgba(224, 151, 58, 0.18);
  color: var(--color-amber-dark);
}

.status-badge--waitlisted {
  background: rgba(74, 90, 106, 0.15);
  color: var(--color-slate);
}

.qualification-warning {
  font-size: 0.76rem;
  color: var(--color-amber-dark);
  margin: 0.4rem 0 0;
}

.shift-card--changed {
  border-color: var(--color-amber);
  border-width: 2px;
}

.change-note {
  font-size: 0.78rem;
  font-weight: 600;
  color: var(--color-amber-dark);
  background: rgba(224, 151, 58, 0.14);
  border-radius: 6px;
  padding: 0.4rem 0.6rem;
  margin: 0 0 0.5rem;
}

.shift-actions {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin: 0 1rem 0.9rem;
  padding-top: 0.6rem;
  border-top: 1px dashed var(--color-line);
}

.position-list {
  margin: 0 1rem 0.9rem;
  padding-top: 0.6rem;
  border-top: 1px dashed var(--color-line);
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.position-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.6rem;
}

.position-name {
  font-size: 0.85rem;
  font-weight: 600;
}

.position-count {
  font-size: 0.75rem;
  font-weight: 400;
  color: var(--color-slate);
}

.interest-button {
  flex-shrink: 0;
  font-size: 0.78rem;
  font-weight: 600;
  padding: 0.4rem 0.8rem;
  color: var(--color-ink);
  background: var(--color-amber);
  border: none;
  border-radius: 8px;
  cursor: pointer;
  white-space: nowrap;
}

.interest-button:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}

.empty-note {
  color: var(--color-slate);
  font-style: italic;
  font-size: 0.85rem;
}

/* Available-shift detail overlay (smaller, no shared component) */
</style>
