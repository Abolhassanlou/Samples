<script setup>
// Work confirmations (in the profile): every shift the worker is confirmed on, one card each. After the
// shift the worker hands in the hours they really worked (start, end, break) — the confirmation signed by
// the client is optional — and can change it until the company approves. The form itself is the same
// one the worker finds right in the job (WorkHoursBox).
import { computed, onMounted, ref } from 'vue'
import WorkHoursBox from '@/components/WorkHoursBox.vue'
import { workHours, refreshWorkHours } from '@/utils/workHoursState'

const loading = ref(true)
onMounted(async () => {
  await refreshWorkHours()
  loading.value = false
})

const rows = computed(() => workHours.list)
const waiting = computed(() => rows.value.filter((r) => r.state === 'todo').length)

const title = (row) => row.event_title || row.shift_title
const day = (row) =>
  new Date(row.starts_at).toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })
const time = (iso) => new Date(iso).toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' })

const BADGES = {
  todo: { text: 'Hand in your hours', cls: 'badge--todo' },
  submitted: { text: 'Waiting for the company', cls: 'badge--wait' },
  approved: { text: 'Approved', cls: 'badge--done' },
  upcoming: { text: 'Not yet', cls: 'badge--muted' },
}
</script>

<template>
  <div>
    <p v-if="loading && rows.length === 0" class="note">Loading…</p>
    <p v-else-if="rows.length === 0" class="note">
      Nothing yet. Every shift you confirm appears here. After it, hand in the hours you worked.
    </p>

    <template v-else>
      <p v-if="waiting" class="lead">{{ waiting }} {{ waiting === 1 ? 'shift is' : 'shifts are' }} waiting for your hours.</p>

      <div v-for="row in rows" :key="row.assignment_id" class="card" :class="{ 'card--muted': row.state === 'upcoming' }">
        <div class="top">
          <span class="name">{{ title(row) }}</span>
          <span class="badge" :class="BADGES[row.state].cls">{{ BADGES[row.state].text }}</span>
        </div>
        <p class="when">{{ day(row) }} · planned {{ time(row.starts_at) }} – {{ time(row.ends_at) }}</p>

        <WorkHoursBox v-if="row.state !== 'upcoming'" :entry="{ id: row.assignment_id }" class="box" />
        <p v-else class="hint">You can hand in your hours after the shift has started.</p>
      </div>
    </template>
  </div>
</template>

<style scoped>
.note {
  margin: 0;
  font-size: 0.82rem;
  line-height: 1.5;
  color: var(--color-slate);
}

.lead {
  margin: 0 0 0.7rem;
  font-size: 0.82rem;
  font-weight: 600;
  color: var(--color-amber-dark);
}

.hint {
  margin: 0.35rem 0 0;
  font-size: 0.74rem;
  color: var(--color-slate);
}

.card {
  border: 1px solid var(--color-line);
  border-radius: 8px;
  padding: 0.8rem;
  margin-bottom: 0.6rem;
}

.card--muted {
  opacity: 0.7;
}

.top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.6rem;
}

.name {
  font-size: 0.88rem;
  font-weight: 700;
  color: var(--color-ink);
}

.badge {
  flex-shrink: 0;
  font-size: 0.7rem;
  font-weight: 600;
  padding: 0.12rem 0.5rem;
  border-radius: 999px;
  white-space: nowrap;
}

.badge--todo {
  background: rgba(224, 151, 58, 0.18);
  color: var(--color-amber-dark);
}

.badge--wait,
.badge--muted {
  background: rgba(74, 90, 106, 0.12);
  color: var(--color-slate);
}

.badge--done {
  background: rgba(76, 139, 108, 0.15);
  color: var(--color-green);
}

.when {
  margin: 0.3rem 0 0.6rem;
  font-size: 0.78rem;
  color: var(--color-slate);
}

.card .box {
  border-top: none;
  padding-top: 0;
}
</style>
