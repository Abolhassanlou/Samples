<script setup>
import { ref, onMounted, computed } from 'vue'
import AppShell from '@/components/layout/AppShell.vue'
import MyShiftDetailSheet from '@/components/MyShiftDetailSheet.vue'
import AvailableShiftSheet from '@/components/AvailableShiftSheet.vue'
import EventCard from '@/components/EventCard.vue'
import EventGroupSheet from '@/components/EventGroupSheet.vue'
import MyEventBlock from '@/components/MyEventBlock.vue'
import { groupByEvent } from '@/utils/eventGroups'
import { formatDateRange, rateLabel } from '@/utils/shiftFormat'
import {
  fetchShifts,
  fetchMyInterests,
  fetchMyAssignments,
  expressInterest,
  confirmAssignment,
} from '@/api/shifts'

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

onMounted(() => loadAll())

// A shift the worker already has an interest or assignment on (for any
// position, or the shift as a whole) shouldn't also show up as
// "available" — it moves to "My shifts" instead.
const committedShiftIds = computed(() => {
  const ids = new Set()
  for (const i of myInterests.value) ids.add(i.shift_id)
  for (const a of myAssignments.value) ids.add(a.shift_id)
  return ids
})

const availableShifts = computed(() => shifts.value.filter((s) => !committedShiftIds.value.has(s.id)))

// "My shifts" — interests and assignments merged into one list, most
// recent first, each tagged with its own kind so the template knows
// which actions/status labels apply.
const myShifts = computed(() => {
  const fromInterests = myInterests.value.map((i) => ({ kind: 'interest', ...i }))
  const fromAssignments = myAssignments.value.map((a) => ({ kind: 'assignment', ...a }))
  return [...fromAssignments, ...fromInterests].sort((a, b) => {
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

// The event card that is open, looked up again from the live lists so the sheet stays
// right after an interest is expressed or a shift is confirmed.
const openEvent = ref(null) // { mode: 'available' | 'mine', key }
const openGroup = computed(() => {
  if (!openEvent.value) return null
  const list = openEvent.value.mode === 'mine' ? myItems.value : availableItems.value
  return list.find((g) => g.key === openEvent.value.key && g.type === 'event') || null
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
      <h1 class="title">Jobs</h1>
    </header>

    <p v-if="loading" class="loading-note">Loading…</p>
    <p v-else-if="actionError" class="error-banner" role="alert">{{ actionError }}</p>

    <template v-else>
      <section class="section">
        <h2 class="section-title">My shifts</h2>
        <p v-if="confirmError" class="error-banner error-banner--inline" role="alert">{{ confirmError }}</p>
        <div v-if="myShifts.length > 0" class="shift-list">
          <template v-for="item in myItems" :key="item.key">
          <MyEventBlock
            v-if="item.type === 'event'"
            :group="item"
            :busy-key="busyKey"
            @open-item="selectedMyShift = $event"
            @confirm="handleConfirm"
            @confirm-all="handleConfirmAll"
          />
          <button
            v-else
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
          </template>
        </div>
        <p v-else class="empty-note">Nothing yet — express interest in a shift below.</p>
      </section>

      <section class="section">
        <h2 class="section-title">Available shifts</h2>
        <div v-if="availableShifts.length > 0" class="shift-list">
          <template v-for="shift in availableItems" :key="shift.key ?? shift.id">
          <EventCard
            v-if="shift.type === 'event'"
            :group="shift"
            mode="available"
            @open="openEvent = { mode: 'available', key: $event.key }"
          />
          <div v-else class="shift-card shift-card--available">
            <button class="shift-card-tap" @click="selectedAvailableShift = shift">
              <div class="shift-card-top">
                <span class="shift-title">{{ shift.title }}</span>
                <span v-if="rateLabel(shift)" class="rate-badge">{{ rateLabel(shift) }}</span>
              </div>
              <p class="shift-meta">{{ formatDateRange(shift) }}</p>
              <p v-if="shift.location_address" class="shift-meta">{{ shift.location_address }}</p>
              <span class="tap-hint">Tap for full details</span>
            </button>

            <!-- Shift with specific roles: one interest button per position -->
            <div v-if="shift.positions?.length > 0" class="position-list">
              <div v-for="position in shift.positions" :key="position.id" class="position-row">
                <span class="position-name">
                  {{ position.role_name }}
                  <span class="position-count">({{ position.confirmed_count }}/{{ position.quantity_needed }})</span>
                </span>
                <button
                  class="interest-button"
                  :disabled="busyKey === `${shift.id}-${position.id}`"
                  @click="handleExpressInterest(shift, position.id)"
                >
                  {{ busyKey === `${shift.id}-${position.id}` ? 'Applying…' : 'Express interest' }}
                </button>
              </div>
            </div>

            <!-- Plain shift, no specific roles -->
            <div v-else class="shift-actions">
              <span class="position-count">{{ shift.confirmed_count }}/{{ shift.quantity_needed }} filled</span>
              <button
                class="interest-button"
                :disabled="busyKey === `${shift.id}-none`"
                @click="handleExpressInterest(shift)"
              >
                {{ busyKey === `${shift.id}-none` ? 'Applying…' : 'Express interest' }}
              </button>
            </div>
          </div>
          </template>
        </div>
        <p v-else class="empty-note">No shifts available right now — check back later.</p>
      </section>
    </template>

    <!-- An event opened from its card: its days and groups. -->
    <EventGroupSheet
      :group="openGroup"
      :mode="openEvent?.mode || 'available'"
      :busy-key="busyKey"
      :error="actionError"
      @close="openEvent = null"
      @interest="handleExpressInterest"
      @interest-all="handleInterestAll"
      @open-item="selectedMyShift = $event"
    />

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
