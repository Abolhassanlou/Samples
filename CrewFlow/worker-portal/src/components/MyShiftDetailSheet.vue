<script setup>
import { ref, computed, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { withdrawInterest, confirmAssignment, fetchMyTeams } from '@/api/shifts'
import CancelRequestSheet from '@/components/CancelRequestSheet.vue'
import WorkHoursBox from '@/components/WorkHoursBox.vue'
import { fetchEventFiles, openEventFile } from '@/api/eventFiles'
import { mapEmbedUrl, mapOpenUrl } from '@/utils/maps'
import { formatFullDate, formatHours, formatTime, formatWeekday } from '@/utils/eventGroups'

const props = defineProps({
  item: { type: Object, default: null }, // { kind: 'interest'|'assignment', shift, ...fields } | null
})

const emit = defineEmits(['close', 'updated'])

const busyKey = ref(null)
const actionError = ref('')
const router = useRouter()
const auth = useAuthStore()

// "Your team": the group (car, crew …) the dispatcher put this worker in for this day.
const teams = ref([])
watch(
  () => props.item,
  async (item) => {
    teams.value = []
    if (item?.kind !== 'assignment') return
    try {
      teams.value = await fetchMyTeams()
    } catch {
      /* the shift itself still shows */
    }
  },
  { immediate: true },
)

const localDay = (iso) => {
  const d = new Date(iso)
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

const team = computed(() => {
  const shift = props.item?.shift
  if (props.item?.kind !== 'assignment' || !shift?.starts_at) return null
  const eventId = shift.event_id ?? shift.event?.id
  return teams.value.find((t) => t.event_id === eventId && t.date === localDay(shift.starts_at)) || null
})

const teammates = computed(() => (team.value?.members || []).filter((m) => m.id !== auth.user?.id))

function openTeamChat() {
  const id = team.value.chat_conversation_id
  emit('close')
  router.push({ name: 'chat', query: { open: id } })
}

// ── The page of one job: where, when, who, the documents ──
const shift = computed(() => props.item?.shift || null)
const isAssignment = computed(() => props.item?.kind === 'assignment')
const isConfirmed = computed(() => isAssignment.value && props.item.status === 'confirmed')

const onlineType = computed(() => shift.value?.location_type === 'online')
const where = computed(() => ({ lat: shift.value?.location_lat, lng: shift.value?.location_lng, address: shift.value?.location_address }))
const mapUrl = computed(() => (onlineType.value ? '' : mapEmbedUrl(where.value)))
const openUrl = computed(() => (onlineType.value ? '' : mapOpenUrl(where.value)))

// The meeting point: where everybody meets first, and when (the company's rule: minutes before or an exact time).
const meeting = computed(() => {
  const s = shift.value
  if (!isAssignment.value || s?.location_type !== 'meeting_point' || !s.meeting_address) return null
  const at = { address: s.meeting_address }
  return { address: s.meeting_address, time: s.meeting_at ? formatTime(s.meeting_at) : '', map: mapEmbedUrl(at), open: mapOpenUrl(at) }
})

const phone = (value) => `tel:${String(value).replace(/[^\d+]/g, '')}`

// The documents (route plan, parking info …) — only once the place is confirmed; the server checks it too.
const files = ref([])
const fileError = ref('')
watch(
  () => [props.item?.id, props.item?.kind, props.item?.status],
  async () => {
    files.value = []
    fileError.value = ''
    const eventId = props.item?.shift?.event_id ?? props.item?.shift?.event?.id
    if (!eventId || !isConfirmed.value) return
    try {
      files.value = await fetchEventFiles(eventId)
    } catch {
      /* the job itself still shows */
    }
  },
  { immediate: true },
)

async function openFile(file) {
  fileError.value = ''
  try {
    await openEventFile(props.item.shift.event_id ?? props.item.shift.event?.id, file)
  } catch {
    fileError.value = 'Could not open this document. Please try again.'
  }
}

function rateLabel(shift) {
  if (!shift) return ''
  if (shift.rate_type === 'hourly' && shift.hourly_rate) return `€${shift.hourly_rate}/hr`
  if (shift.rate_type === 'fixed' && shift.fixed_amount) return `€${shift.fixed_amount} fixed`
  return ''
}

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

async function handleWithdraw() {
  busyKey.value = 'withdraw'
  actionError.value = ''
  try {
    await withdrawInterest(props.item.shift_id)
    emit('updated')
    emit('close')
  } catch (error) {
    actionError.value = error.response?.data?.message || 'Could not withdraw. Please try again.'
  } finally {
    busyKey.value = null
  }
}

async function handleConfirm() {
  busyKey.value = 'confirm'
  actionError.value = ''
  try {
    await confirmAssignment(props.item.id)
    emit('updated')
    emit('close')
  } catch (error) {
    actionError.value = error.response?.data?.message || 'Could not confirm. Please try again.'
  } finally {
    busyKey.value = null
  }
}

// A shift that has already started can no longer be called off.
const hasStarted = computed(() => !!props.item?.shift?.starts_at && new Date(props.item.shift.starts_at) <= new Date())

// "I can't come" opens a small form (a reason from a list, or written) — the request is sent from there.
const showCancel = ref(false)

function handleCancelSent() {
  showCancel.value = false
  emit('updated')
  emit('close')
}
</script>

<template>
  <div v-if="item" class="page" role="dialog" aria-modal="true" :aria-label="shift?.title">
    <header class="bar">
      <button type="button" class="back" aria-label="Back" @click="$emit('close')">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
          <path d="M15 5l-7 7 7 7" stroke-linecap="round" stroke-linejoin="round" />
        </svg>
      </button>
      <div class="bar-main">
        <h2 class="bar-title">{{ shift?.title }}</h2>
        <span class="status-badge" :class="statusClass(item)">{{ statusLabel(item) }}</span>
      </div>
      <span v-if="shift?.starts_at" class="bar-date">{{ formatFullDate(shift.starts_at) }}</span>
    </header>

    <div class="body">
      <div v-if="item.change_note" class="change-note change-note--sheet">
        <strong>This shift was updated since you confirmed:</strong>
        <p>{{ item.change_note }}</p>
      </div>

      <p v-if="item.qualification_warning" class="qualification-warning">
        Note: you may not fully meet this shift's usual requirements.
      </p>

      <!-- When -->
      <section class="card">
        <h3 class="card-label">Scheduled time{{ onlineType ? '' : ' & location' }}</h3>
        <div class="line-main">
          <span class="line-name">{{ shift?.title }}</span>
          <span class="line-time">{{ shift?.starts_at ? formatHours(shift) : '' }}</span>
        </div>
        <p v-if="item.role_name || rateLabel(shift)" class="line-sub">
          <template v-if="item.role_name">{{ item.role_name }}</template>
          <template v-if="item.role_name && rateLabel(shift)"> · </template>
          <strong v-if="rateLabel(shift)" class="rate">{{ rateLabel(shift) }}</strong>
        </p>
      </section>

      <!-- Details: the day, the address and what the company wrote -->
      <section class="card">
        <h3 class="card-label">Job details</h3>
        <div class="day-line">
          <span v-if="shift?.starts_at" class="weekday">{{ formatWeekday(shift.starts_at) }}</span>
          <span v-if="shift?.starts_at" class="day-date">{{ formatFullDate(shift.starts_at) }}</span>
          <span v-if="isConfirmed" class="tick" title="Confirmed" aria-label="Confirmed">✓</span>
        </div>

        <template v-if="onlineType">
          <p class="where">💻 Online</p>
          <template v-if="shift?.online_link || shift?.online_instructions">
            <a v-if="shift.online_link" class="join" :href="shift.online_link" target="_blank" rel="noopener">Join the meeting</a>
            <p v-if="shift.online_instructions" class="text">{{ shift.online_instructions }}</p>
          </template>
          <p v-else-if="shift?.has_online_link" class="muted">The link appears here once your place is confirmed.</p>
        </template>
        <div v-else-if="shift?.location_address" class="place">
          <p class="where">📍 {{ shift.location_address }}</p>
          <a v-if="openUrl" class="place-link" :href="openUrl" target="_blank" rel="noopener">Open in Maps</a>
        </div>

        <p v-if="shift?.description" class="text">{{ shift.description }}</p>

        <div v-if="mapUrl && !meeting" class="map">
          <iframe :src="mapUrl" class="map-frame" title="Map" loading="lazy" referrerpolicy="no-referrer-when-downgrade" allowfullscreen />
        </div>
      </section>

      <!-- Who to call -->
      <section v-if="shift?.internal_contact_name || shift?.client_contact_name" class="card">
        <h3 class="card-label">Contact</h3>
        <div v-if="shift.internal_contact_name" class="person">
          <span class="person-name">{{ shift.internal_contact_name }}</span>
          <a v-if="shift.internal_contact_phone" class="person-phone" :href="phone(shift.internal_contact_phone)">{{ shift.internal_contact_phone }}</a>
        </div>
        <div v-if="shift.client_contact_name" class="person">
          <span class="person-name">{{ shift.client_contact_name }} <span class="muted">· on site</span></span>
          <a v-if="shift.client_contact_phone" class="person-phone" :href="phone(shift.client_contact_phone)">{{ shift.client_contact_phone }}</a>
        </div>
      </section>

      <section v-if="team" class="card card--team">
        <h3 class="card-label">Your team · {{ team.name }}</h3>
        <p v-if="team.leader_name" class="team-line">
          <strong>{{ team.is_leader ? 'You are the lead / driver' : `Lead / driver: ${team.leader_name}` }}</strong>
        </p>
        <p class="team-line">
          <span class="team-label">With</span>
          {{ teammates.length ? teammates.map((m) => m.name).join(', ') : 'no one else yet' }}
        </p>
        <p v-if="team.note" class="team-note">{{ team.note }}</p>
        <button v-if="team.chat_conversation_id" type="button" class="sheet-button" @click="openTeamChat">💬 Team chat</button>
      </section>

      <!-- Where everybody meets first -->
      <section v-if="meeting" class="card card--flush">
        <div class="meeting-head">
          <div>
            <h3 class="card-label">Meeting point</h3>
            <p class="meeting-address">{{ meeting.address }}</p>
          </div>
          <div v-if="meeting.time" class="meeting-time">
            <span class="card-label">Time</span>
            <strong>{{ meeting.time }}</strong>
          </div>
        </div>
        <div v-if="meeting.map" class="map">
          <iframe :src="meeting.map" class="map-frame" title="Meeting point map" loading="lazy" referrerpolicy="no-referrer-when-downgrade" allowfullscreen />
        </div>
        <a v-if="meeting.open" class="place-link place-link--pad" :href="meeting.open" target="_blank" rel="noopener">Open in Maps</a>
      </section>

      <!-- The documents of the job, each with the name the company gave it -->
      <button v-for="file in files" :key="file.id" type="button" class="card card--tap" @click="openFile(file)">
        <span class="card-main">
          <span class="card-label">Documents</span>
          <span class="doc-name">{{ file.is_image ? '🖼' : '📄' }} {{ file.name }}</span>
        </span>
        <span class="arrow" aria-hidden="true">→</span>
      </button>
      <p v-if="fileError" class="error-banner">{{ fileError }}</p>

      <!-- After the shift: the hours, with the client's signed confirmation if there is one -->
      <section v-if="isConfirmed && shift?.starts_at && new Date(shift.starts_at) <= new Date()" class="card">
        <h3 class="card-label">Timesheet &amp; co</h3>
        <WorkHoursBox :entry="item" class="hours-in-page" />
      </section>

      <p v-if="actionError" class="error-banner" role="alert">{{ actionError }}</p>

      <p v-if="item.kind === 'assignment' && item.cancellation_requested" class="status-badge status-badge--pending asked">
        Cancellation requested — waiting for the company
      </p>
    </div>

    <footer
      v-if="item.kind === 'interest' || (isAssignment && (item.status === 'pending_worker_confirmation' || (item.status === 'confirmed' && !item.cancellation_requested && !hasStarted)))"
      class="foot"
    >
      <button v-if="item.kind === 'interest'" class="sheet-button sheet-button--danger" :disabled="busyKey === 'withdraw'" @click="handleWithdraw">
        {{ busyKey === 'withdraw' ? 'Withdrawing…' : 'Withdraw interest' }}
      </button>
      <button v-if="isAssignment && item.status === 'pending_worker_confirmation'" class="sheet-button sheet-button--confirm" :disabled="busyKey === 'confirm'" @click="handleConfirm">
        {{ busyKey === 'confirm' ? 'Confirming…' : 'Confirm' }}
      </button>
      <button v-if="isAssignment && item.status === 'confirmed' && !item.cancellation_requested && !hasStarted" class="sheet-button sheet-button--danger" @click="showCancel = true">
        I can't come
      </button>
    </footer>

    <CancelRequestSheet :item="showCancel ? item : null" @close="showCancel = false" @sent="handleCancelSent" />
  </div>
</template>

<style scoped>
.page {
  position: fixed;
  inset: 0;
  z-index: 30; /* the cancel form opens above it (40) */
  display: flex;
  flex-direction: column;
  overflow-y: auto;
  background: var(--color-paper);
}

.bar {
  position: sticky;
  top: 0;
  z-index: 2;
  display: flex;
  align-items: center;
  gap: 0.7rem;
  padding: calc(0.7rem + env(safe-area-inset-top)) 1rem 0.8rem;
  color: #fff;
  background: var(--color-ink);
}

.back {
  flex-shrink: 0;
  width: 2.3rem;
  height: 2.3rem;
  display: flex;
  align-items: center;
  justify-content: center;
  background: rgba(255, 255, 255, 0.12);
  border: none;
  border-radius: 50%;
  color: #fff;
  cursor: pointer;
}

.back svg {
  width: 1.2rem;
  height: 1.2rem;
}

.bar-main {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 0.25rem;
}

.bar-title {
  margin: 0;
  max-width: 100%;
  font-family: var(--font-display);
  font-size: 1.05rem;
  font-weight: 700;
  line-height: 1.25;
  overflow-wrap: anywhere;
}

.bar-date {
  flex-shrink: 0;
  font-size: 1rem;
  font-weight: 700;
}

.body {
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  padding: 0.9rem 1rem 1.5rem;
}

.card {
  display: block;
  width: 100%;
  box-sizing: border-box;
  margin: 0;
  padding: 0.85rem 1rem;
  text-align: left;
  font: inherit;
  color: var(--color-ink);
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 12px;
  box-shadow: 0 1px 3px rgba(28, 37, 48, 0.06);
}

.card--flush {
  padding: 0;
  overflow: hidden;
}

.card--tap {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.8rem;
  cursor: pointer;
}

.card--team {
  background: rgba(76, 139, 108, 0.08);
  border-color: rgba(76, 139, 108, 0.3);
}

.card-label {
  margin: 0 0 0.35rem;
  font-size: 0.72rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.06em;
  color: var(--color-amber-dark);
}

.card-main {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.card-main .card-label {
  margin-bottom: 0.2rem;
}

.doc-name {
  font-size: 0.98rem;
  font-weight: 700;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.arrow {
  flex-shrink: 0;
  font-size: 1.2rem;
  color: var(--color-slate);
}

.line-main {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 0.8rem;
}

.line-name {
  font-size: 0.98rem;
  font-weight: 700;
  min-width: 0;
  overflow-wrap: anywhere;
}

.line-time {
  flex-shrink: 0;
  font-size: 0.98rem;
  font-weight: 700;
}

.line-sub {
  margin: 0.25rem 0 0;
  font-size: 0.85rem;
  color: var(--color-slate);
}

.rate {
  color: var(--color-green);
}

.day-line {
  display: flex;
  align-items: center;
  gap: 0.6rem;
  margin-bottom: 0.5rem;
}

.weekday {
  padding: 0.2rem 0.6rem;
  border-radius: 8px;
  background: rgba(74, 90, 106, 0.12);
  font-size: 0.85rem;
  font-weight: 700;
  color: var(--color-slate);
}

.day-date {
  font-size: 1.1rem;
  font-weight: 700;
}

.tick {
  margin-left: auto;
  width: 1.7rem;
  height: 1.7rem;
  display: flex;
  align-items: center;
  justify-content: center;
  border: 2px solid var(--color-green);
  border-radius: 50%;
  font-size: 0.95rem;
  font-weight: 700;
  color: var(--color-green);
}

.place {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 0.8rem;
}

.where {
  margin: 0;
  font-size: 0.92rem;
  font-weight: 600;
}

.place-link {
  flex-shrink: 0;
  font-size: 0.85rem;
  font-weight: 700;
  color: var(--color-amber-dark);
  text-decoration: none;
}

.place-link--pad {
  display: block;
  padding: 0.7rem 1rem;
}

.join {
  display: inline-block;
  margin-top: 0.5rem;
  padding: 0.55rem 1rem;
  border-radius: 8px;
  background: var(--color-amber);
  color: var(--color-ink);
  font-weight: 700;
  text-decoration: none;
}

.text {
  margin: 0.8rem 0 0;
  padding-top: 0.8rem;
  border-top: 1px solid var(--color-line);
  font-size: 0.9rem;
  line-height: 1.55;
  white-space: pre-line;
}

.muted {
  font-weight: 400;
  font-size: 0.85rem;
  color: var(--color-slate);
}

.map {
  height: 11rem;
  margin-top: 0.8rem;
  border-radius: 10px;
  overflow: hidden;
  background: rgba(74, 90, 106, 0.1);
}

.card--flush .map {
  margin-top: 0;
  border-radius: 0;
}

.map-frame {
  display: block;
  width: 100%;
  height: 100%;
  border: 0;
}

.meeting-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 1rem;
  padding: 0.85rem 1rem;
}

.meeting-address {
  margin: 0;
  font-size: 1rem;
  font-weight: 700;
}

.meeting-time {
  flex-shrink: 0;
  text-align: right;
}

.meeting-time strong {
  display: block;
  font-size: 1.15rem;
}

.person {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.8rem;
  padding: 0.35rem 0;
}

.person-name {
  font-size: 0.95rem;
  font-weight: 700;
}

.person-phone {
  flex-shrink: 0;
  font-size: 0.9rem;
  font-weight: 700;
  color: var(--color-amber-dark);
  text-decoration: none;
}

.team-line {
  margin: 0 0 0.3rem;
  font-size: 0.85rem;
}

.team-label {
  display: inline-block;
  margin-right: 0.3rem;
  font-size: 0.72rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.03em;
  color: var(--color-slate);
}

.team-note {
  margin: 0.4rem 0 0.6rem;
  font-size: 0.85rem;
  white-space: pre-line;
}

.status-badge {
  display: inline-block;
  font-size: 0.7rem;
  font-weight: 600;
  padding: 0.15rem 0.55rem;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.16);
  color: #fff;
  white-space: nowrap;
}

.status-badge--confirmed {
  background: rgba(76, 139, 108, 0.9);
}

.status-badge--pending {
  background: var(--color-amber);
  color: var(--color-ink);
}

.status-badge--waitlisted {
  background: rgba(255, 255, 255, 0.22);
}

.asked {
  align-self: flex-start;
  background: rgba(224, 151, 58, 0.18);
  color: var(--color-amber-dark);
}

.qualification-warning {
  margin: 0;
  font-size: 0.78rem;
  color: var(--color-amber-dark);
}

.change-note {
  font-size: 0.78rem;
  font-weight: 600;
  color: var(--color-amber-dark);
  background: rgba(224, 151, 58, 0.14);
  border-radius: 10px;
  padding: 0.7rem 0.85rem;
}

.change-note strong {
  display: block;
  font-size: 0.8rem;
  margin-bottom: 0.3rem;
}

.change-note p {
  font-weight: 400;
  margin: 0;
  font-size: 0.85rem;
  color: var(--color-ink);
}

.error-banner {
  margin: 0;
  color: var(--color-danger);
  background: rgba(181, 83, 63, 0.08);
  border: 1px solid rgba(181, 83, 63, 0.25);
  border-radius: 8px;
  padding: 0.75rem 1rem;
  font-size: 0.85rem;
}

.card .hours-in-page {
  border-top: none;
  padding-top: 0;
}

.foot {
  position: sticky;
  bottom: 0;
  z-index: 2;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  padding: 0.75rem 1rem calc(0.9rem + env(safe-area-inset-bottom));
  background: var(--color-paper);
  border-top: 1px solid var(--color-line);
}

.sheet-button {
  width: 100%;
  padding: 0.75rem;
  font-size: 0.92rem;
  font-weight: 600;
  border-radius: 10px;
  border: 1px solid var(--color-line);
  background: #fff;
  cursor: pointer;
}

.sheet-button--danger {
  color: var(--color-danger);
  border-color: rgba(181, 83, 63, 0.35);
}

.sheet-button--confirm {
  color: #fff;
  background: var(--color-green);
  border: none;
}

.sheet-button:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}
</style>
