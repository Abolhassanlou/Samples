<script setup>
// Teams inside an event: a car, a crew, a station — per day. Pick a day, split the
// people assigned that day into teams of N (one click), then adjust: rename, set the
// lead/driver, seats, a note, move people. Each team gets its own chat automatically.
import { ref, computed, onMounted, watch } from 'vue'
import { useRouter } from 'vue-router'
import {
  fetchTeams, createTeam, updateTeam, deleteTeam, addTeamMember, removeTeamMember, splitDay, copyTeams,
} from '@/api/teams'
import { askConfirm } from '@/utils/confirm'

// `date` set = inline mode: just that one day, no heading or day tabs (used inside the days table).
const props = defineProps({
  eventId: { type: Number, required: true },
  date: { type: String, default: '' },
})
const emit = defineEmits(['changed'])
const single = computed(() => Boolean(props.date))
const router = useRouter()

const days = ref([])
const loading = ref(true)
const busy = ref(false)
const error = ref('')
const activeDate = ref(props.date)
const size = ref(4)
const copying = ref(false)
const copyTo = ref([])

const dayLabel = (date) => {
  const [y, m, d] = date.split('-').map(Number)
  return new Date(y, m - 1, d).toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' })
}

// Inline mode: a day nobody is assigned to yet is still a day — teams can be prepared in advance.
const day = computed(() => days.value.find((d) => d.date === activeDate.value) || (single.value ? { date: props.date, shift_capacity: 0, workers: [], teams: [] } : null))
const unassigned = computed(() => (day.value?.workers || []).filter((w) => !w.team_id))
const otherDays = computed(() => days.value.filter((d) => d.date !== activeDate.value && d.workers.length > 0))
const teamName = (id) => day.value?.teams.find((t) => t.id === id)?.name || ''

function apply(payload) {
  days.value = payload.days
  if (props.date) {
    activeDate.value = props.date
    return
  }
  if (!days.value.some((d) => d.date === activeDate.value)) {
    // First look: the first day that still needs teams, else the first day.
    activeDate.value = (days.value.find((d) => d.workers.length && !d.teams.length) || days.value[0])?.date || ''
  }
}

function message(e) {
  const errors = e.response?.data?.errors
  if (errors) return Object.values(errors).flat()[0]
  return e.response?.data?.message || 'That did not work. Please try again.'
}

async function run(fn) {
  busy.value = true
  error.value = ''
  try {
    apply(await fn())
    emit('changed')
  } catch (e) {
    error.value = message(e)
    // Show what is really saved, not what the field now says.
    try { apply(await fetchTeams(props.eventId)) } catch { /* keep the old picture */ }
  } finally {
    busy.value = false
  }
}

onMounted(async () => {
  try {
    apply(await fetchTeams(props.eventId))
  } catch (e) {
    error.value = message(e)
  } finally {
    loading.value = false
  }
})

// The event page calls this when assignments change, so the panel never shows stale people.
async function reload() {
  try {
    apply(await fetchTeams(props.eventId))
  } catch { /* keep what is shown */ }
}
defineExpose({ reload })

watch(activeDate, () => { copying.value = false; copyTo.value = []; error.value = '' })

async function split() {
  const n = Math.max(1, Math.floor(Number(size.value) || 0))
  if (day.value.teams.length) {
    const ok = await askConfirm({
      title: 'Replace this day’s teams?',
      message: `The ${day.value.teams.length} team${day.value.teams.length === 1 ? '' : 's'} of ${dayLabel(activeDate.value)} are removed — with their chats — and new ones are made.`,
      confirmLabel: 'Yes, replace them',
    })
    if (!ok) return
  }
  await run(() => splitDay(props.eventId, activeDate.value, n))
}

const addTeam = () => run(() => createTeam(props.eventId, { date: activeDate.value, capacity: day.value.shift_capacity || day.value.teams[0]?.capacity || null }))

async function removeTeam(team) {
  const ok = await askConfirm({
    title: `Delete “${team.name}”?`,
    message: team.members.length
      ? `Its ${team.members.length} ${team.members.length === 1 ? 'person goes' : 'people go'} back to “Not in a team”, and the team’s chat is deleted.`
      : 'The team’s chat is deleted too.',
    confirmLabel: 'Yes, delete the team',
  })
  if (ok) await run(() => deleteTeam(props.eventId, team.id))
}

// Fields save as soon as they are left — no extra button.
function saveField(team, field, value) {
  const clean = field === 'capacity' ? (value === '' || value === null ? null : Math.max(1, Math.floor(Number(value)))) : String(value ?? '').trim()
  if (field === 'name' && !clean) return run(() => fetchTeams(props.eventId)) // empty name: keep the old one
  if ((team[field] ?? '') === (clean ?? '')) return undefined
  return run(() => updateTeam(props.eventId, team.id, { [field]: clean }))
}

const setLeader = (team, workerId) => run(() => updateTeam(props.eventId, team.id, { leader_id: workerId ? Number(workerId) : null }))
const addMember = (team, workerId) => workerId && run(() => addTeamMember(props.eventId, team.id, Number(workerId)))
const removeMember = (team, member) => run(() => removeTeamMember(props.eventId, team.id, member.id))

// Everyone of the day who is not in this team yet (those in another team move over).
const candidates = (team) => (day.value?.workers || []).filter((w) => w.team_id !== team.id)

async function copy() {
  const dates = [...copyTo.value]
  if (!dates.length) return
  const hasTeams = dates.filter((d) => days.value.find((x) => x.date === d)?.teams.length)
  if (hasTeams.length) {
    const ok = await askConfirm({
      title: 'Replace teams on the other days?',
      message: `${hasTeams.map(dayLabel).join(', ')} already ${hasTeams.length === 1 ? 'has' : 'have'} teams — they are replaced (their chats are deleted).`,
      confirmLabel: 'Yes, replace them',
    })
    if (!ok) return
  }
  await run(() => copyTeams(props.eventId, activeDate.value, dates))
  copying.value = false
  copyTo.value = []
}

const openChat = (team) => router.push({ name: 'chat', query: { open: team.chat_conversation_id } })
</script>

<template>
  <section class="teams" :class="{ 'teams--inline': single }">
    <div v-if="!single" class="teams-head">
      <h2 class="teams-title">Teams</h2>
      <p class="teams-lead">Cars, crews, stations — split the people assigned to a day into groups. Each team gets its own chat.</p>
    </div>

    <p v-if="loading" class="note">Loading…</p>
    <p v-else-if="!days.length && !single" class="note">No one is assigned to this event yet. Assign workers to a day first, then make teams here.</p>

    <template v-else>
      <div v-if="!single" class="day-tabs" role="tablist">
        <button
          v-for="d in days"
          :key="d.date"
          type="button"
          role="tab"
          class="day-tab"
          :class="{ 'day-tab--on': d.date === activeDate }"
          :aria-selected="d.date === activeDate"
          @click="activeDate = d.date"
        >
          {{ dayLabel(d.date) }}
          <span class="day-tab-count">{{ d.teams.length ? `${d.teams.length} ${d.teams.length === 1 ? 'team' : 'teams'}` : `${d.workers.length} assigned` }}</span>
        </button>
      </div>

      <p v-if="error" class="error" role="alert">{{ error }}</p>

      <template v-if="day">
        <div v-if="day.workers.length" class="split-bar">
          <span>
            {{ day.workers.length }} {{ day.workers.length === 1 ? 'person' : 'people' }} assigned<template v-if="day.shift_capacity"> of {{ day.shift_capacity }} needed</template> —
          </span>
          <label class="split-size">
            teams of
            <input v-model.number="size" type="number" min="1" max="99" class="size-input" @keydown.enter.prevent="split" />
          </label>
          <button type="button" class="primary" :disabled="busy" @click="split">
            {{ day.teams.length ? 'Split again' : 'Create teams' }}
          </button>
          <button type="button" class="ghost" :disabled="busy" @click="addTeam">+ Empty team</button>
          <button v-if="day.teams.length && otherDays.length" type="button" class="ghost" @click="copying = !copying">Copy to other days…</button>
        </div>
        <div v-else class="split-bar">
          <span>
            Nobody is assigned on this day yet — assign people first (Find workers), or prepare teams now and fill them later.
            <template v-if="day.shift_capacity">A new team gets {{ day.shift_capacity }} seats (the shift needs {{ day.shift_capacity }}) — you can raise it.</template>
          </span>
          <button type="button" class="ghost" :disabled="busy" @click="addTeam">+ Empty team</button>
        </div>

        <div v-if="copying" class="copy-box">
          <span class="copy-label">Copy these teams to:</span>
          <label v-for="d in otherDays" :key="d.date" class="copy-day">
            <input v-model="copyTo" type="checkbox" :value="d.date" /> {{ dayLabel(d.date) }}
          </label>
          <button type="button" class="primary" :disabled="busy || !copyTo.length" @click="copy">Copy</button>
          <p class="copy-hint">Only people who are also assigned on that day come along.</p>
        </div>

        <div v-if="unassigned.length && day.teams.length" class="pool">
          <span class="pool-label">Not in a team ({{ unassigned.length }}):</span>
          <span v-for="w in unassigned" :key="w.id" class="pool-chip">{{ w.name }}</span>
        </div>

        <div class="team-grid">
          <article v-for="team in day.teams" :key="team.id" class="team" :class="{ 'team--full': team.capacity && team.members.length >= team.capacity }">
            <header class="team-top">
              <input
                class="team-name"
                type="text"
                :value="team.name"
                maxlength="60"
                aria-label="Team name"
                @change="saveField(team, 'name', $event.target.value)"
              />
              <span class="seats" :class="{ 'seats--over': team.capacity && team.members.length > team.capacity }">
                {{ team.members.length }}<template v-if="team.capacity">/{{ team.capacity }}</template>
              </span>
              <button type="button" class="icon-btn" title="Delete this team" aria-label="Delete this team" @click="removeTeam(team)">×</button>
            </header>

            <ul class="members">
              <li v-for="m in team.members" :key="m.id" class="member">
                <span class="member-name">{{ m.name }}</span>
                <span v-if="team.leader_id === m.id" class="lead-tag">lead</span>
                <button type="button" class="icon-btn icon-btn--small" :title="`Take ${m.name} out of the team`" :aria-label="`Remove ${m.name}`" @click="removeMember(team, m)">×</button>
              </li>
              <li v-if="!team.members.length" class="empty-members">No one yet</li>
            </ul>

            <select
              v-if="candidates(team).length && (!team.capacity || team.members.length < team.capacity)"
              class="add-select"
              aria-label="Add a person"
              @change="addMember(team, $event.target.value); $event.target.value = ''"
            >
              <option value="">+ Add a person…</option>
              <option v-for="w in candidates(team)" :key="w.id" :value="w.id">{{ w.name }}{{ w.team_id ? ` (now in ${teamName(w.team_id)})` : '' }}</option>
            </select>
            <p v-else-if="team.capacity && team.members.length >= team.capacity" class="full-note">Full — raise the seats to add more.</p>

            <div class="row">
              <label class="mini">
                <span>Lead / driver</span>
                <select :value="team.leader_id || ''" :disabled="!team.members.length" @change="setLeader(team, $event.target.value)">
                  <option value="">—</option>
                  <option v-for="m in team.members" :key="m.id" :value="m.id">{{ m.name }}</option>
                </select>
              </label>
              <label class="mini mini--seats">
                <span>Seats</span>
                <input type="number" min="1" max="99" :value="team.capacity ?? ''" placeholder="∞" :title="day.shift_capacity ? `The shift needs ${day.shift_capacity} on this day — you can set more.` : ''" @change="saveField(team, 'capacity', $event.target.value)" />
              </label>
            </div>

            <label class="mini">
              <span>Note for the team</span>
              <textarea rows="2" :value="team.note || ''" placeholder="Meeting point, time, what to bring…" @change="saveField(team, 'note', $event.target.value)"></textarea>
            </label>

            <button v-if="team.chat_conversation_id" type="button" class="chat-link" @click="openChat(team)">💬 Open team chat</button>
            <p v-else-if="team.chat_purged_at" class="chat-hint">The chat was deleted automatically (see Event settings → Team chats).</p>
            <p v-else class="chat-hint">The chat opens when the first person joins.</p>
          </article>
        </div>
      </template>
    </template>
  </section>
</template>

<style scoped>
.teams {
  margin-top: 2rem;
}

.teams--inline {
  margin-top: 0;
  padding: 0.6rem 0 0.4rem;
}

.teams-title {
  font-family: var(--font-display);
  font-size: 1.1rem;
  margin: 0 0 0.2rem;
}

.teams-lead,
.note {
  margin: 0 0 1rem;
  font-size: 0.88rem;
  color: var(--color-slate);
}

.error {
  margin: 0 0 0.8rem;
  font-size: 0.85rem;
  color: var(--color-danger);
}

.day-tabs {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
  margin-bottom: 1rem;
}

.day-tab {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  padding: 0.45rem 0.8rem;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  font: inherit;
  font-size: 0.85rem;
  font-weight: 600;
  color: var(--color-ink);
  cursor: pointer;
}

.day-tab--on {
  background: rgba(224, 151, 58, 0.16);
  border-color: var(--color-amber);
}

.day-tab-count {
  font-size: 0.72rem;
  font-weight: 500;
  color: var(--color-slate);
}

.split-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.6rem;
  margin-bottom: 1rem;
  font-size: 0.9rem;
}

.split-size {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
}

.size-input {
  width: 4rem;
  padding: 0.4rem 0.5rem;
  border: 1px solid var(--color-line);
  border-radius: 6px;
  font: inherit;
  background: #fff;
}

.primary,
.ghost {
  padding: 0.5rem 0.9rem;
  border-radius: 8px;
  font: inherit;
  font-size: 0.85rem;
  font-weight: 600;
  cursor: pointer;
}

.primary {
  background: var(--color-amber);
  border: 1px solid var(--color-amber);
  color: var(--color-ink);
}

.ghost {
  background: #fff;
  border: 1px solid var(--color-line);
  color: var(--color-ink);
}

.primary:disabled,
.ghost:disabled {
  opacity: 0.55;
  cursor: default;
}

.copy-box {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.8rem;
  padding: 0.8rem 1rem;
  margin-bottom: 1rem;
  background: var(--color-paper);
  border-radius: 8px;
  font-size: 0.85rem;
}

.copy-label {
  font-weight: 600;
}

.copy-day {
  display: inline-flex;
  align-items: center;
  gap: 0.3rem;
}

.copy-hint {
  flex-basis: 100%;
  margin: 0;
  font-size: 0.78rem;
  color: var(--color-slate);
}

.pool {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.4rem;
  margin-bottom: 1rem;
  font-size: 0.85rem;
}

.pool-label {
  font-weight: 600;
  margin-right: 0.2rem;
}

.pool-chip {
  padding: 0.15rem 0.6rem;
  background: rgba(181, 83, 63, 0.1);
  color: var(--color-danger);
  border-radius: 999px;
  font-size: 0.8rem;
  font-weight: 600;
}

.team-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
  gap: 1rem;
}

.team {
  display: flex;
  flex-direction: column;
  gap: 0.7rem;
  padding: 1rem;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 10px;
}

.team--full {
  border-color: rgba(76, 139, 108, 0.5);
}

.team-top {
  display: flex;
  align-items: center;
  gap: 0.5rem;
}

.team-name {
  flex: 1;
  min-width: 0;
  padding: 0.3rem 0.4rem;
  border: 1px solid transparent;
  border-radius: 6px;
  font: inherit;
  font-size: 0.98rem;
  font-weight: 700;
  background: transparent;
}

.team-name:hover,
.team-name:focus {
  border-color: var(--color-line);
  background: #fff;
}

.seats {
  font-size: 0.8rem;
  font-weight: 700;
  padding: 0.15rem 0.55rem;
  border-radius: 999px;
  background: rgba(74, 90, 106, 0.12);
  color: var(--color-slate);
}

.seats--over {
  background: rgba(181, 83, 63, 0.14);
  color: var(--color-danger);
}

.icon-btn {
  width: 1.5rem;
  height: 1.5rem;
  padding: 0;
  background: none;
  border: none;
  border-radius: 50%;
  font-size: 1.1rem;
  line-height: 1;
  color: var(--color-slate);
  cursor: pointer;
}

.icon-btn:hover {
  background: rgba(181, 83, 63, 0.12);
  color: var(--color-danger);
}

.icon-btn--small {
  width: 1.2rem;
  height: 1.2rem;
  font-size: 0.95rem;
}

.members {
  list-style: none;
  margin: 0;
  padding: 0;
}

.member {
  display: flex;
  align-items: center;
  gap: 0.4rem;
  padding: 0.3rem 0;
  border-bottom: 1px solid var(--color-line);
  font-size: 0.88rem;
}

.member-name {
  flex: 1;
  min-width: 0;
}

.lead-tag {
  padding: 0.05rem 0.45rem;
  border-radius: 999px;
  background: rgba(224, 151, 58, 0.2);
  color: var(--color-amber-dark);
  font-size: 0.7rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.03em;
}

.empty-members,
.full-note,
.chat-hint {
  margin: 0;
  font-size: 0.8rem;
  font-style: italic;
  color: var(--color-slate);
}

.add-select,
.mini select,
.mini input,
.mini textarea {
  width: 100%;
  box-sizing: border-box;
  padding: 0.4rem 0.5rem;
  border: 1px solid var(--color-line);
  border-radius: 6px;
  font: inherit;
  font-size: 0.85rem;
  background: #fff;
}

.mini textarea {
  resize: vertical;
}

.row {
  display: flex;
  gap: 0.6rem;
}

.mini {
  display: block;
  flex: 1;
  min-width: 0;
}

.mini--seats {
  flex: 0 0 5rem;
}

.mini span {
  display: block;
  margin-bottom: 0.2rem;
  font-size: 0.74rem;
  font-weight: 600;
  color: var(--color-slate);
}

.chat-link {
  align-self: flex-start;
  padding: 0;
  background: none;
  border: none;
  font: inherit;
  font-size: 0.85rem;
  font-weight: 600;
  color: var(--color-amber-dark);
  cursor: pointer;
}
</style>
