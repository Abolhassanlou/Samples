<script setup>
// One day of a job as a page of its own: the map, the date, what the day is about, the worker's
// own shifts of that day (with their state) and the shifts that are still open — with the button
// that applies for them. The parent (JobsView) builds `day` from its live lists, so the page
// keeps itself right after an interest is expressed or a shift is confirmed.
import { computed, onBeforeUnmount, onMounted } from 'vue'
import { formatHours, groupName } from '@/utils/eventGroups'
import { mapEmbedUrl, mapOpenUrl } from '@/utils/maps'
import { rateLabel } from '@/utils/shiftFormat'

const props = defineProps({
  day: { type: Object, required: true }, // { eventId, title, dayKey, weekday, date, dayNumber, eventOpenDays, location, coords, description, note, mine[], open[] }
  eventOpen: { type: Array, default: () => [] }, // every shift of this job still open, on any day
  eventAwaiting: { type: Array, default: () => [] }, // the worker's assignments of this job waiting for a confirmation
  busyKey: { type: String, default: null },
  error: { type: String, default: '' },
})
const emit = defineEmits(['close', 'interest', 'interest-all', 'open-item', 'confirm', 'confirm-all'])

function onKey(event) {
  if (event.key === 'Escape') emit('close')
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))

const where = computed(() => ({ lat: props.day.coords?.lat, lng: props.day.coords?.lng, address: props.day.location }))
const embedUrl = computed(() => mapEmbedUrl(where.value))
const openUrl = computed(() => mapOpenUrl(where.value))

const text = computed(() => props.day.note || props.day.description || '')
const several = computed(() => (props.day.eventOpenDays || 1) > 1)

const name = (shift) => groupName(shift, props.day.title)

// ── What the worker already has on this day ──
function stateOf(item) {
  if (item.kind === 'assignment') {
    return item.status === 'confirmed'
      ? { text: 'Confirmed', cls: 'state--confirmed' }
      : { text: 'Please confirm', cls: 'state--pending' }
  }
  return item.status === 'waitlisted' ? { text: 'Waitlisted', cls: 'state--waiting' } : { text: 'Applied', cls: 'state--waiting' }
}

const mine = computed(() =>
  props.day.mine.map((item) => ({
    item,
    name: name(item.shift),
    time: formatHours(item.shift),
    state: stateOf(item),
    needsConfirm: item.kind === 'assignment' && item.status !== 'confirmed',
  })),
)

// ── What is still open ──
// Every way of applying: a shift without roles is one choice, a shift with roles one per role.
const choices = computed(() =>
  props.day.open.flatMap((shift) =>
    shift.positions?.length ? shift.positions.map((position) => ({ shift, positionId: position.id })) : [{ shift, positionId: null }],
  ),
)

// A day with exactly one way to apply gets the big button at the bottom; with several (groups or
// roles) the worker picks one, so each has its own button.
const single = computed(() => (choices.value.length === 1 ? choices.value[0] : null))

const keyOf = (shift, positionId) => `${shift.id}-${positionId ?? 'none'}`

// The same group (e.g. "Service") on the other open days of the job — apply for all of them at once.
function allDaysOf(shift) {
  if (shift.positions?.length) return []
  const group = name(shift)
  const same = props.eventOpen.filter((s) => !s.positions?.length && name(s) === group)
  return same.length > 1 ? same : []
}

const allKey = computed(() => `all-${props.day.eventId}`)
const singleAllDays = computed(() => (single.value ? allDaysOf(single.value.shift) : []))

const openRows = computed(() =>
  props.day.open.map((shift) => ({
    shift,
    name: name(shift),
    time: formatHours(shift),
    rate: rateLabel(shift),
    all: allDaysOf(shift),
  })),
)

const confirmAllKey = computed(() => `confirm-all-ev-${props.day.eventId}`)
</script>

<template>
  <div class="page" role="dialog" aria-modal="true" :aria-label="day.title">
    <header class="bar">
      <button type="button" class="back" aria-label="Back" @click="emit('close')">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
          <path d="M15 5l-7 7 7 7" stroke-linecap="round" stroke-linejoin="round" />
        </svg>
      </button>
      <h2 class="bar-title">{{ day.title }}</h2>
    </header>

    <div v-if="embedUrl" class="map">
      <iframe
        :src="embedUrl"
        class="map-frame"
        title="Map"
        loading="lazy"
        referrerpolicy="no-referrer-when-downgrade"
        allowfullscreen
      />
    </div>

    <div class="body">
      <p v-if="several" class="tag">Multi-day job · day {{ day.dayNumber }} of {{ day.eventOpenDays }}</p>
      <p class="date"><span class="weekday">{{ day.weekday }}</span>{{ day.date }}</p>

      <div v-if="day.location" class="place">
        <p class="place-text">📍 {{ day.location }}</p>
        <a v-if="openUrl" class="place-link" :href="openUrl" target="_blank" rel="noopener">Open in Maps</a>
      </div>
      <a v-else-if="openUrl" class="place-link" :href="openUrl" target="_blank" rel="noopener">Open in Maps</a>

      <p v-if="text" class="text">{{ text }}</p>

      <p v-if="error" class="error" role="alert">{{ error }}</p>

      <!-- The worker's own shifts of this day -->
      <section v-if="mine.length" class="block">
        <h3 class="block-title">Your shifts this day</h3>
        <div v-for="row in mine" :key="`${row.item.kind}-${row.item.id}`" class="row" :class="{ 'row--changed': row.item.change_note }">
          <button type="button" class="row-main" @click="emit('open-item', row.item)">
            <span class="row-top">
              <span class="row-name">{{ row.name || 'Shift' }}</span>
              <span class="state" :class="row.state.cls">{{ row.state.text }}</span>
            </span>
            <span class="row-time">{{ row.time }}<template v-if="row.item.role_name"> · {{ row.item.role_name }}</template></span>
            <span v-if="row.item.change_note" class="row-changed">⚠ Updated — {{ row.item.change_note }}</span>
          </button>
          <button
            v-if="row.needsConfirm"
            type="button"
            class="confirm"
            :disabled="busyKey === `confirm-${row.item.id}`"
            @click="emit('confirm', row.item)"
          >
            {{ busyKey === `confirm-${row.item.id}` ? '…' : 'Confirm' }}
          </button>
        </div>
        <button
          v-if="eventAwaiting.length > 1"
          type="button"
          class="outline"
          :disabled="busyKey === confirmAllKey"
          @click="emit('confirm-all', eventAwaiting, `ev-${day.eventId}`)"
        >
          {{ busyKey === confirmAllKey ? 'Confirming…' : `Confirm all ${eventAwaiting.length} days waiting for you` }}
        </button>
      </section>

      <!-- Shifts of this day that are still open -->
      <section v-if="openRows.length" class="block">
        <h3 class="block-title">{{ mine.length ? 'Still open this day' : 'Shifts this day' }}</h3>
        <div v-for="row in openRows" :key="row.shift.id" class="row row--open">
          <div class="row-main row-main--static">
            <span class="row-top">
              <span class="row-name">{{ row.name || 'Shift' }}</span>
              <span v-if="row.rate" class="rate">{{ row.rate }}</span>
            </span>
            <span class="row-time">
              {{ row.time }}
              <span class="muted">· {{ row.shift.confirmed_count ?? 0 }}/{{ row.shift.quantity_needed ?? 0 }} filled</span>
            </span>
          </div>

          <div v-if="row.shift.positions?.length" class="positions">
            <div v-for="position in row.shift.positions" :key="position.id" class="position">
              <span>{{ position.role_name }} <span class="muted">({{ position.confirmed_count }}/{{ position.quantity_needed }})</span></span>
              <button
                v-if="!single"
                type="button"
                class="interest"
                :disabled="busyKey === keyOf(row.shift, position.id)"
                @click="emit('interest', row.shift, position.id)"
              >
                {{ busyKey === keyOf(row.shift, position.id) ? 'Applying…' : 'Express interest' }}
              </button>
            </div>
          </div>
          <template v-else-if="!single">
            <button
              type="button"
              class="interest interest--wide"
              :disabled="busyKey === keyOf(row.shift, null)"
              @click="emit('interest', row.shift)"
            >
              {{ busyKey === keyOf(row.shift, null) ? 'Applying…' : 'Express interest' }}
            </button>
            <button
              v-if="row.all.length"
              type="button"
              class="outline"
              :disabled="busyKey === allKey"
              @click="emit('interest-all', row.all, day.eventId)"
            >
              {{ busyKey === allKey ? 'Applying…' : `Express interest on all ${row.all.length} open days` }}
            </button>
          </template>
        </div>
      </section>

      <p v-if="!mine.length && !openRows.length" class="empty">Nothing to do on this day.</p>
    </div>

    <!-- The one way to apply for this day -->
    <footer v-if="single" class="cta-bar">
      <button
        type="button"
        class="cta"
        :disabled="busyKey === keyOf(single.shift, single.positionId)"
        @click="emit('interest', single.shift, single.positionId)"
      >
        {{ busyKey === keyOf(single.shift, single.positionId) ? 'Applying…' : 'Express interest for this job now' }}
      </button>
      <button
        v-if="singleAllDays.length"
        type="button"
        class="cta-secondary"
        :disabled="busyKey === allKey"
        @click="emit('interest-all', singleAllDays, day.eventId)"
      >
        {{ busyKey === allKey ? 'Applying…' : `…or on all ${singleAllDays.length} open days of this job` }}
      </button>
    </footer>
  </div>
</template>

<style scoped>
.page {
  position: fixed;
  inset: 0;
  z-index: 25; /* above the tab bar and the list, below the sheets (30) it opens */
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
  gap: 0.6rem;
  padding: calc(0.6rem + env(safe-area-inset-top)) 1rem 0.6rem;
  background: var(--color-paper);
  border-bottom: 1px solid var(--color-line);
}

.back {
  flex-shrink: 0;
  width: 2.4rem;
  height: 2.4rem;
  display: flex;
  align-items: center;
  justify-content: center;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 50%;
  color: var(--color-ink);
  cursor: pointer;
}

.back svg {
  width: 1.2rem;
  height: 1.2rem;
}

.bar-title {
  margin: 0;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-family: var(--font-display);
  font-size: 1.1rem;
  font-weight: 700;
  color: var(--color-ink);
}

.map {
  height: 13rem;
  background: rgba(74, 90, 106, 0.1);
}

.map-frame {
  display: block;
  width: 100%;
  height: 100%;
  border: 0;
}

.body {
  flex: 1;
  padding: 1rem 1.25rem 1.5rem;
}

.tag {
  margin: 0 0 0.3rem;
  font-size: 0.78rem;
  font-weight: 600;
  color: var(--color-amber-dark);
}

.date {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  margin: 0 0 0.6rem;
  font-size: 1.1rem;
  font-weight: 700;
  color: var(--color-ink);
}

.weekday {
  padding: 0.2rem 0.6rem;
  border-radius: 8px;
  background: rgba(74, 90, 106, 0.12);
  font-size: 0.85rem;
  color: var(--color-slate);
}

.place {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 0.8rem;
}

.place-text {
  margin: 0;
  font-size: 0.9rem;
  color: var(--color-ink);
}

.place-link {
  flex-shrink: 0;
  font-size: 0.85rem;
  font-weight: 700;
  color: var(--color-amber-dark);
  text-decoration: none;
}

.text {
  margin: 0.9rem 0 0;
  font-size: 0.9rem;
  line-height: 1.5;
  white-space: pre-line;
  color: var(--color-ink);
}

.error {
  margin: 0.9rem 0 0;
  color: var(--color-danger);
  background: rgba(181, 83, 63, 0.08);
  border: 1px solid rgba(181, 83, 63, 0.25);
  border-radius: 8px;
  padding: 0.6rem 0.8rem;
  font-size: 0.85rem;
}

.block {
  margin-top: 1.25rem;
}

.block-title {
  margin: 0 0 0.5rem;
  font-size: 0.72rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.06em;
  color: var(--color-slate);
}

.row {
  display: flex;
  align-items: center;
  gap: 0.6rem;
  flex-wrap: wrap;
  margin-bottom: 0.5rem;
  padding: 0.7rem 0.85rem;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 10px;
}

.row--changed {
  border-color: var(--color-amber);
}

.row-main {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
  align-items: stretch;
  padding: 0;
  background: none;
  border: none;
  font: inherit;
  text-align: left;
  color: inherit;
  cursor: pointer;
}

.row-main--static {
  cursor: default;
}

.row-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.row-name {
  font-size: 0.92rem;
  font-weight: 700;
  color: var(--color-ink);
}

.row-time {
  font-size: 0.85rem;
  font-weight: 600;
  color: var(--color-slate);
}

.row-changed {
  font-size: 0.78rem;
  font-weight: 600;
  color: var(--color-amber-dark);
}

.muted {
  font-weight: 400;
  color: var(--color-slate);
}

.rate {
  font-size: 0.78rem;
  font-weight: 700;
  color: var(--color-green);
}

.state {
  font-size: 0.7rem;
  font-weight: 600;
  padding: 0.12rem 0.5rem;
  border-radius: 999px;
  white-space: nowrap;
  background: rgba(74, 90, 106, 0.12);
  color: var(--color-slate);
}

.state--confirmed {
  background: rgba(76, 139, 108, 0.15);
  color: var(--color-green);
}

.state--pending {
  background: rgba(224, 151, 58, 0.18);
  color: var(--color-amber-dark);
}

.confirm {
  flex-shrink: 0;
  padding: 0.5rem 0.9rem;
  border: 1px solid var(--color-green);
  border-radius: 8px;
  background: var(--color-green);
  color: #fff;
  font: inherit;
  font-size: 0.85rem;
  font-weight: 700;
  cursor: pointer;
}

.positions {
  width: 100%;
  display: flex;
  flex-direction: column;
  gap: 0.4rem;
  padding-top: 0.5rem;
  border-top: 1px dashed var(--color-line);
}

.position {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.6rem;
  font-size: 0.85rem;
  font-weight: 600;
}

.interest {
  flex-shrink: 0;
  padding: 0.45rem 0.85rem;
  border: none;
  border-radius: 8px;
  background: var(--color-amber);
  color: var(--color-ink);
  font: inherit;
  font-size: 0.8rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
}

.interest--wide {
  width: 100%;
  padding: 0.6rem;
  font-size: 0.88rem;
}

.outline {
  width: 100%;
  margin-top: 0.1rem;
  padding: 0.55rem;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  background: #fff;
  color: var(--color-ink);
  font: inherit;
  font-size: 0.82rem;
  font-weight: 700;
  cursor: pointer;
}

.confirm:disabled,
.interest:disabled,
.outline:disabled,
.cta:disabled,
.cta-secondary:disabled {
  opacity: 0.6;
  cursor: default;
}

.empty {
  margin-top: 1.5rem;
  font-size: 0.88rem;
  font-style: italic;
  color: var(--color-slate);
}

.cta-bar {
  position: sticky;
  bottom: 0;
  z-index: 2;
  display: flex;
  flex-direction: column;
  gap: 0.4rem;
  padding: 0.75rem 1.25rem calc(0.9rem + env(safe-area-inset-bottom));
  background: var(--color-paper);
  border-top: 1px solid var(--color-line);
}

.cta {
  width: 100%;
  padding: 0.85rem;
  border: none;
  border-radius: 12px;
  background: var(--color-amber);
  color: var(--color-ink);
  font: inherit;
  font-size: 1rem;
  font-weight: 700;
  cursor: pointer;
}

.cta-secondary {
  padding: 0.4rem;
  border: none;
  background: none;
  color: var(--color-amber-dark);
  font: inherit;
  font-size: 0.82rem;
  font-weight: 700;
  cursor: pointer;
}
</style>
