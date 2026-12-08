<script setup>
// The small accounting: what the approved shifts cost, one month at a time — hourly cost, fixed cost, transport and
// extra costs the company adds (bonus, ...). Grouped by worker or by event, and exportable to Excel.
import { ref, reactive, computed, onMounted, watch } from 'vue'

const vFocus = { mounted: (el) => el.focus() }
import { formatMoney, currencySymbol, loadAccounting } from '@/utils/accounting'
import { fetchWorkCosts, addWorkCost, setWorkPay, setWorkPayForMany, deleteWorkCost, downloadWorkCostsExcel } from '@/api/workConfirmations'

const month = ref('') // YYYY-MM; empty = the server picks (this month, or the latest with data)
const data = ref(null)
const loading = ref(true)
const errorMessage = ref('')

let savedGroup = 'worker'
try {
  savedGroup = localStorage.getItem('accounting.groupBy') === 'event' ? 'event' : 'worker'
} catch {
  /* storage not available — fine */
}
const groupBy = ref(savedGroup)
watch(groupBy, (v) => {
  try {
    localStorage.setItem('accounting.groupBy', v)
  } catch {
    /* ignore */
  }
})

async function load() {
  loading.value = true
  errorMessage.value = ''
  try {
    data.value = await fetchWorkCosts(month.value || undefined)
    month.value = data.value.month
  } catch {
    errorMessage.value = 'Could not load the costs.'
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  loadAccounting()
  load()
})

function go(delta) {
  const [y, m] = month.value.split('-').map(Number)
  const d = new Date(y, m - 1 + delta, 1)
  month.value = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`
  load()
}

const monthLabel = (key) => {
  const [y, m] = key.split('-').map(Number)
  return new Date(y, m - 1, 1).toLocaleDateString(undefined, { month: 'long', year: 'numeric' })
}

const money = (n) => formatMoney(n)
const symbol = computed(() => currencySymbol())
const dash = (n) => (Number(n) ? money(n) : '–')
const hoursText = (h) => {
  const total = Math.round(h * 60)
  const hh = Math.floor(total / 60)
  const mm = total % 60
  return hh ? (mm ? `${hh} h ${mm} min` : `${hh} h`) : `${mm} min`
}
const dayText = (iso) => {
  const [y, m, d] = iso.split('-').map(Number)
  return new Date(y, m - 1, d).toLocaleDateString(undefined, { weekday: 'short', day: '2-digit', month: '2-digit' })
}

const groups = computed(() => {
  const byWorker = groupBy.value === 'worker'
  const map = new Map()
  for (const row of data.value?.rows || []) {
    const label = (byWorker ? row.worker_name : row.event_title) || (byWorker ? 'Unknown worker' : 'No event')
    if (!map.has(label)) map.set(label, [])
    map.get(label).push(row)
  }
  const sum = (items, key) => items.reduce((s, r) => s + Number(r[key] || 0), 0)
  return [...map.entries()]
    .sort((a, b) => a[0].localeCompare(b[0]))
    .map(([label, items]) => ({ label, items, hours: sum(items, 'hours'), total: sum(items, 'total') }))
})

// Adding an extra cost to one row
const adding = ref(null) // work_log_id
const form = reactive({ label: '', amount: '' })
const saving = ref(false)
const rowError = ref('')

// Setting the pay of one row by hand: the hourly rate (hourly shift) or the fixed amount (fixed shift), and transport
const paying = ref(null) // work_log_id
const pay = reactive({ rate: '', fixed: '', transport: '' })

function startPaying(row) {
  adding.value = null
  paying.value = row.work_log_id
  pay.rate = row.rate || ''
  pay.fixed = row.fixed_cost || ''
  pay.transport = row.transport || ''
  rowError.value = ''
}

async function savePay(row) {
  saving.value = true
  rowError.value = ''
  try {
    await setWorkPay(row.work_log_id, {
      rate: pay.rate === '' ? 0 : pay.rate,
      fixed_amount: pay.fixed === '' ? 0 : pay.fixed,
      transport_amount: pay.transport === '' ? null : pay.transport,
    })
    paying.value = null
    await load()
  } catch (e) {
    rowError.value = e.response?.data?.message || 'Could not save the pay.'
  } finally {
    saving.value = false
  }
}

// Pay for a whole role at once: every worker of one role at one event, in the month shown
const rolesOpen = ref(false)
const overwrite = ref(false)
const notice = ref('')
const roleForms = reactive({}) // key -> { rate, fixed, transport }
const roleBusy = ref('')

const roleSets = computed(() => {
  const map = new Map()
  for (const row of data.value?.rows || []) {
    const event = row.event_title || 'No event'
    const role = row.role || 'No role'
    const key = `${event}\u0001${role}`
    if (!map.has(key)) map.set(key, { key, event, role, ids: [], missing: 0 })
    const set = map.get(key)
    set.ids.push(row.work_log_id)
    if (row.missing_pay) set.missing++
  }
  return [...map.values()].sort((a, b) => a.event.localeCompare(b.event) || a.role.localeCompare(b.role))
})

const roleForm = (key) => (roleForms[key] ||= { rate: '', fixed: '', transport: '' })
const roleFilled = (key) => ['rate', 'fixed', 'transport'].some((f) => roleForm(key)[f] !== '')

async function applyRole(set) {
  const f = roleForm(set.key)
  const payload = { work_log_ids: set.ids, only_missing: !overwrite.value }
  if (f.rate !== '') payload.rate = f.rate
  if (f.fixed !== '') payload.fixed_amount = f.fixed
  if (f.transport !== '') payload.transport_amount = f.transport
  roleBusy.value = set.key
  notice.value = ''
  errorMessage.value = ''
  try {
    const result = await setWorkPayForMany(payload)
    notice.value = `${set.event} · ${set.role}: pay set for ${result.updated} ${result.updated === 1 ? 'person' : 'people'}` + (result.skipped ? `, ${result.skipped} skipped (they already had pay)` : '')
    roleForms[set.key] = { rate: '', fixed: '', transport: '' }
    await load()
  } catch (e) {
    errorMessage.value = e.response?.data?.message || 'Could not set the pay.'
  } finally {
    roleBusy.value = ''
  }
}

// Editing a cell right in the table: click Hourly (€ per hour), Fixed or Transport, type, Enter. Only that value is sent.
const cell = ref(null) // { id, field: 'rate' | 'fixed' | 'transport' }
const cellValue = ref('')
const FIELD = { rate: 'rate', fixed: 'fixed_amount', transport: 'transport_amount' }
const isEditing = (row, field) => cell.value?.id === row.work_log_id && cell.value.field === field

function editCell(row, field) {
  const current = { rate: row.rate, fixed: row.fixed_cost, transport: row.transport }[field]
  cell.value = { id: row.work_log_id, field }
  cellValue.value = current > 0 ? String(current) : ''
}

async function saveCell(row) {
  if (!cell.value) return // escaped
  const { field } = cell.value
  const value = cellValue.value === '' ? 0 : Number(cellValue.value)
  cell.value = null
  if (!(value >= 0)) return
  errorMessage.value = ''
  try {
    await setWorkPay(row.work_log_id, { [FIELD[field]]: value })
    await load()
  } catch (e) {
    errorMessage.value = e.response?.data?.message || 'Could not save the pay.'
  }
}

function startAdding(row) {
  paying.value = null
  adding.value = row.work_log_id
  form.label = ''
  form.amount = ''
  rowError.value = ''
}

async function saveCost(row) {
  saving.value = true
  rowError.value = ''
  try {
    await addWorkCost(row.work_log_id, { label: form.label, amount: form.amount })
    adding.value = null
    await load()
  } catch (e) {
    rowError.value = e.response?.data?.message || 'Could not add this cost.'
  } finally {
    saving.value = false
  }
}

async function removeCost(cost) {
  try {
    await deleteWorkCost(cost.id)
    await load()
  } catch {
    errorMessage.value = 'Could not remove this cost.'
  }
}

const exporting = ref(false)
async function exportExcel() {
  exporting.value = true
  try {
    await downloadWorkCostsExcel(month.value, groupBy.value)
  } catch {
    errorMessage.value = 'Could not create the Excel file.'
  } finally {
    exporting.value = false
  }
}
</script>

<template>
  <div class="panel">
    <div class="top">
      <div class="stepper">
        <button type="button" class="arrow" aria-label="Previous month" :disabled="loading" @click="go(-1)">‹</button>
        <select v-if="data" class="month-select" :value="month" @change="month = $event.target.value; load()">
          <option v-if="!data.months.some((m) => m.month === month)" :value="month">{{ monthLabel(month) }}</option>
          <option v-for="m in data.months" :key="m.month" :value="m.month">{{ monthLabel(m.month) }} · {{ m.shifts }} · {{ money(m.total) }}</option>
        </select>
        <button type="button" class="arrow" aria-label="Next month" :disabled="loading" @click="go(1)">›</button>
      </div>
      <div class="right">
        <div class="group-switch" role="group" aria-label="Group by">
          <span class="group-label">Group by</span>
          <button type="button" class="seg" :class="{ 'seg--on': groupBy === 'worker' }" @click="groupBy = 'worker'">Worker</button>
          <button type="button" class="seg" :class="{ 'seg--on': groupBy === 'event' }" @click="groupBy = 'event'">Event</button>
        </div>
        <button type="button" class="excel" :disabled="exporting || !data || !data.rows.length" @click="exportExcel">
          {{ exporting ? 'Creating…' : '⬇ Excel' }}
        </button>
      </div>
    </div>

    <p v-if="errorMessage" class="error-banner">{{ errorMessage }}</p>
    <p v-if="loading && !data" class="note">Loading…</p>

    <template v-if="data">
      <p v-if="notice" class="notice">{{ notice }}</p>

      <div v-if="data.rows.length" class="roles">
        <button type="button" class="roles-toggle" @click="rolesOpen = !rolesOpen">
          {{ rolesOpen ? '▾' : '▸' }} Set pay by role
          <span class="roles-hint">enter the pay once for everyone with the same role at an event</span>
        </button>
        <div v-if="rolesOpen" class="roles-body">
          <label class="overwrite"><input v-model="overwrite" type="checkbox" /> Also overwrite people who already have pay</label>
          <div v-for="set in roleSets" :key="set.key" class="role-line">
            <div class="role-name">
              <span class="role-event">{{ set.event }}</span>
              <strong>{{ set.role }}</strong>
              <span class="role-count">{{ set.ids.length }} {{ set.ids.length === 1 ? 'person' : 'people' }}<template v-if="set.missing"> · {{ set.missing }} without pay</template></span>
            </div>
            <label class="pay-field">{{ symbol }} per hour<input v-model="roleForm(set.key).rate" type="number" min="0" step="0.01" class="add-amount" /></label>
            <label class="pay-field">Fixed {{ symbol }}<input v-model="roleForm(set.key).fixed" type="number" min="0" step="0.01" class="add-amount" /></label>
            <label class="pay-field">Transport {{ symbol }}<input v-model="roleForm(set.key).transport" type="number" min="0" step="0.01" class="add-amount" /></label>
            <button type="button" class="primary" :disabled="roleBusy === set.key || !roleFilled(set.key)" @click="applyRole(set)">
              {{ roleBusy === set.key ? 'Saving…' : `Apply to ${set.ids.length}` }}
            </button>
          </div>
        </div>
      </div>

      <div class="tiles">
        <div class="tile"><span class="tile-label">Hours</span><span class="tile-value">{{ hoursText(data.totals.hours) }}</span></div>
        <div class="tile"><span class="tile-label">Hourly cost</span><span class="tile-value">{{ money(data.totals.hourly_cost) }}</span></div>
        <div class="tile"><span class="tile-label">Fixed cost</span><span class="tile-value">{{ money(data.totals.fixed_cost) }}</span></div>
        <div class="tile"><span class="tile-label">Transport</span><span class="tile-value">{{ money(data.totals.transport) }}</span></div>
        <div class="tile"><span class="tile-label">Other costs</span><span class="tile-value">{{ money(data.totals.extra_total) }}</span></div>
        <div class="tile tile--total"><span class="tile-label">Total</span><span class="tile-value">{{ money(data.totals.total) }}</span></div>
      </div>

      <p v-if="data.rows.length === 0" class="note">No approved hours in {{ monthLabel(month) }}.</p>

      <section v-for="group in groups" :key="group.label" class="group">
        <h2 class="group-head">
          <span>{{ group.label }}</span>
          <span class="group-meta">{{ group.items.length }} {{ group.items.length === 1 ? 'shift' : 'shifts' }} · {{ hoursText(group.hours) }} · {{ money(group.total) }}</span>
        </h2>

        <div class="scroll">
          <table class="table">
            <thead>
              <tr>
                <th>Day</th>
                <th>{{ groupBy === 'worker' ? 'Event · shift' : 'Worker' }}</th>
                <th class="num">Hours</th>
                <th class="num">Hourly</th>
                <th class="num">Fixed</th>
                <th class="num">Transport</th>
                <th>Other costs</th>
                <th class="num">Total</th>
              </tr>
            </thead>
            <tbody>
              <template v-for="row in group.items" :key="row.work_log_id">
                <tr>
                  <td class="day">{{ dayText(row.work_date) }}</td>
                  <td>
                    <template v-if="groupBy === 'worker'">{{ [row.event_title, row.shift_title].filter(Boolean).filter((t, i, a) => a.indexOf(t) === i).join(' · ') }}</template>
                    <template v-else>{{ row.worker_name }}<span class="sub"> · {{ row.shift_title }}</span></template>
                    <span v-if="row.role" class="role">{{ row.role }}</span>
                  </td>
                  <td class="num">{{ hoursText(row.hours) }}</td>
                  <td class="num">
                    <input v-if="isEditing(row, 'rate')" v-model="cellValue" v-focus type="number" min="0" step="0.01" class="cell-input" :placeholder="`${symbol} / hour`" @keydown.enter="$event.target.blur()" @keydown.esc="cell = null" @blur="saveCell(row)" />
                    <button v-else type="button" class="cell-btn" :class="{ 'cell-btn--add': !(row.hourly_cost > 0) }" title="Click to set the hourly cost" @click="editCell(row, 'rate')">
                      {{ row.hourly_cost > 0 ? money(row.hourly_cost) : '+ hourly' }}
                      <span v-if="row.rate > 0" class="rate">{{ money(row.rate) }}/h</span>
                      <span v-else-if="row.missing_pay" class="rate rate--missing">no pay set</span>
                    </button>
                  </td>
                  <td class="num">
                    <input v-if="isEditing(row, 'fixed')" v-model="cellValue" v-focus type="number" min="0" step="0.01" class="cell-input" :placeholder="`${symbol} fixed`" @keydown.enter="$event.target.blur()" @keydown.esc="cell = null" @blur="saveCell(row)" />
                    <button v-else type="button" class="cell-btn" :class="{ 'cell-btn--add': !(row.fixed_cost > 0) }" title="Click to set the fixed cost" @click="editCell(row, 'fixed')">
                      {{ row.fixed_cost > 0 ? money(row.fixed_cost) : '+ fixed' }}
                    </button>
                  </td>
                  <td class="num">
                    <input v-if="isEditing(row, 'transport')" v-model="cellValue" v-focus type="number" min="0" step="0.01" class="cell-input" :placeholder="`${symbol} transport`" @keydown.enter="$event.target.blur()" @keydown.esc="cell = null" @blur="saveCell(row)" />
                    <button v-else type="button" class="cell-btn" :class="{ 'cell-btn--add': !(row.transport > 0) }" title="Click to set the transport" @click="editCell(row, 'transport')">
                      {{ row.transport > 0 ? money(row.transport) : '+ transport' }}
                    </button>
                  </td>
                  <td class="other">
                    <span v-for="c in row.extras" :key="c.id" class="chip">
                      {{ c.label }} {{ money(c.amount) }}
                      <button type="button" class="chip-x" :aria-label="`Remove ${c.label}`" @click="removeCost(c)">×</button>
                    </span>
                    <button type="button" class="plus" @click="adding === row.work_log_id ? (adding = null) : startAdding(row)">
                      {{ adding === row.work_log_id ? '–' : '+ cost' }}
                    </button>
                    <button type="button" class="plus" @click="paying === row.work_log_id ? (paying = null) : startPaying(row)">
                      {{ paying === row.work_log_id ? '–' : '✎ pay' }}
                    </button>
                  </td>
                  <td class="num strong">{{ money(row.total) }}</td>
                </tr>
                <tr v-if="adding === row.work_log_id" class="add-row">
                  <td colspan="8">
                    <div class="add">
                      <input v-model="form.label" type="text" maxlength="80" placeholder="What for (e.g. Bonus)" class="add-label" />
                      <input v-model="form.amount" type="number" min="0.01" step="0.01" :placeholder="symbol" class="add-amount" />
                      <button type="button" class="primary" :disabled="saving || !form.label.trim() || !(Number(form.amount) > 0)" @click="saveCost(row)">
                        {{ saving ? 'Saving…' : 'Add cost' }}
                      </button>
                      <span v-if="rowError" class="error-text">{{ rowError }}</span>
                    </div>
                  </td>
                </tr>
                <tr v-if="paying === row.work_log_id" class="add-row">
                  <td colspan="8">
                    <div class="add">
                      <label class="pay-field">
                        Hourly cost ({{ symbol }} per hour)
                        <input v-model="pay.rate" type="number" min="0" step="0.01" class="add-amount" />
                      </label>
                      <label class="pay-field">
                        Fixed cost ({{ symbol }})
                        <input v-model="pay.fixed" type="number" min="0" step="0.01" class="add-amount" />
                      </label>
                      <label class="pay-field">
                        Transport ({{ symbol }})
                        <input v-model="pay.transport" type="number" min="0" step="0.01" class="add-amount" />
                      </label>
                      <button type="button" class="primary" :disabled="saving || !(Number(pay.rate || 0) >= 0) || !(Number(pay.fixed || 0) >= 0)" @click="savePay(row)">
                        {{ saving ? 'Saving…' : 'Save pay' }}
                      </button>
                      <span v-if="rowError" class="error-text">{{ rowError }}</span>
                    </div>
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>
      </section>
    </template>
  </div>
</template>

<style scoped>
.panel {
  max-width: 980px;
}

.top {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.8rem;
  margin-bottom: 1rem;
}

.stepper,
.right,
.group-switch {
  display: flex;
  align-items: center;
  gap: 0.4rem;
}

.right {
  gap: 0.9rem;
}

.arrow {
  width: 2rem;
  height: 2rem;
  font: inherit;
  font-size: 1.1rem;
  color: var(--color-ink);
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  cursor: pointer;
}

.month-select {
  font: inherit;
  font-size: 0.9rem;
  font-weight: 600;
  padding: 0.4rem 0.6rem;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 8px;
}

.group-label {
  margin-right: 0.2rem;
  font-size: 0.78rem;
  font-weight: 600;
  color: var(--color-slate);
}

.seg {
  padding: 0.35rem 0.85rem;
  font: inherit;
  font-size: 0.82rem;
  font-weight: 600;
  color: var(--color-slate);
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  cursor: pointer;
}

.seg--on {
  color: var(--color-ink);
  border-color: var(--color-amber);
  box-shadow: inset 0 0 0 1px var(--color-amber);
}

.excel {
  padding: 0.4rem 1rem;
  font: inherit;
  font-size: 0.85rem;
  font-weight: 700;
  color: var(--color-ink);
  background: var(--color-amber);
  border: none;
  border-radius: 8px;
  cursor: pointer;
}

.excel:disabled,
.primary:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.note {
  color: var(--color-slate);
}

.error-banner {
  color: var(--color-danger);
  background: rgba(181, 83, 63, 0.08);
  border: 1px solid rgba(181, 83, 63, 0.25);
  border-radius: 8px;
  padding: 0.75rem 1rem;
}

.error-text {
  font-size: 0.82rem;
  color: var(--color-danger);
}

.tiles {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(130px, 1fr));
  gap: 0.6rem;
  margin-bottom: 1.4rem;
}

.tile {
  display: flex;
  flex-direction: column;
  gap: 0.15rem;
  padding: 0.7rem 0.9rem;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 10px;
}

.tile--total {
  border-color: var(--color-amber);
}

.tile-label {
  font-size: 0.72rem;
  font-weight: 600;
  color: var(--color-slate);
}

.tile-value {
  font-size: 1.05rem;
  font-weight: 700;
}

.group {
  margin-bottom: 1.6rem;
}

.group-head {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 1rem;
  margin: 0 0 0.6rem;
  padding-bottom: 0.35rem;
  font-family: var(--font-display);
  font-size: 1.05rem;
  font-weight: 700;
  border-bottom: 2px solid var(--color-line);
}

.group-meta {
  font-family: inherit;
  font-size: 0.8rem;
  font-weight: 600;
  color: var(--color-slate);
}

.scroll {
  overflow-x: auto;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 10px;
}

.table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.85rem;
}

.table th,
.table td {
  padding: 0.55rem 0.7rem;
  text-align: left;
  vertical-align: top;
  border-bottom: 1px solid var(--color-line);
}

.table tbody tr:last-child td {
  border-bottom: none;
}

.table th {
  font-size: 0.72rem;
  font-weight: 600;
  color: var(--color-slate);
  white-space: nowrap;
}

.num {
  text-align: right !important;
  white-space: nowrap;
}

.strong {
  font-weight: 700;
}

.day {
  white-space: nowrap;
  color: var(--color-slate);
}

.sub {
  color: var(--color-slate);
}

.role {
  display: block;
  font-size: 0.74rem;
  font-weight: 600;
  color: var(--color-amber-dark);
}

.rate {
  display: block;
  font-size: 0.7rem;
  color: var(--color-slate);
}

.notice {
  margin: 0 0 0.8rem;
  padding: 0.55rem 0.9rem;
  font-size: 0.85rem;
  color: var(--color-green);
  background: rgba(76, 139, 108, 0.1);
  border-radius: 8px;
}

.roles {
  margin-bottom: 1.2rem;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 10px;
}

.roles-toggle {
  width: 100%;
  padding: 0.7rem 0.9rem;
  font: inherit;
  font-size: 0.9rem;
  font-weight: 700;
  text-align: left;
  color: var(--color-ink);
  background: none;
  border: none;
  cursor: pointer;
}

.roles-hint {
  margin-left: 0.6rem;
  font-size: 0.75rem;
  font-weight: 400;
  color: var(--color-slate);
}

.roles-body {
  padding: 0 0.9rem 0.9rem;
}

.overwrite {
  display: block;
  margin-bottom: 0.7rem;
  font-size: 0.8rem;
  color: var(--color-slate);
}

.role-line {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  gap: 0.7rem;
  padding: 0.6rem 0;
  border-top: 1px solid var(--color-line);
}

.role-name {
  flex: 1;
  min-width: 12rem;
  display: flex;
  flex-direction: column;
  font-size: 0.88rem;
}

.role-event,
.role-count {
  font-size: 0.74rem;
  color: var(--color-slate);
}

.cell-btn {
  padding: 0.15rem 0.35rem;
  font: inherit;
  text-align: right;
  color: inherit;
  background: none;
  border: 1px solid transparent;
  border-radius: 6px;
  cursor: pointer;
}

.cell-btn:hover {
  background: rgba(224, 151, 58, 0.12);
}

.cell-btn--add {
  font-size: 0.75rem;
  font-weight: 600;
  color: var(--color-amber-dark);
  border: 1px dashed var(--color-line);
  border-radius: 999px;
}

.cell-input {
  width: 6.5rem;
  padding: 0.3rem 0.45rem;
  font: inherit;
  font-size: 0.85rem;
  text-align: right;
  border: 1px solid var(--color-amber);
  border-radius: 6px;
}

.rate--missing {
  font-weight: 600;
  color: var(--color-danger);
}

.pay-field {
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
  font-size: 0.72rem;
  font-weight: 600;
  color: var(--color-slate);
}

.other {
  min-width: 11rem;
}

.chip {
  display: inline-flex;
  align-items: center;
  gap: 0.25rem;
  margin: 0 0.3rem 0.25rem 0;
  padding: 0.1rem 0.2rem 0.1rem 0.55rem;
  font-size: 0.75rem;
  background: rgba(224, 151, 58, 0.15);
  border-radius: 999px;
}

.chip-x {
  width: 1.1rem;
  height: 1.1rem;
  padding: 0;
  font: inherit;
  line-height: 1;
  color: var(--color-slate);
  background: none;
  border: none;
  cursor: pointer;
}

.plus {
  padding: 0.1rem 0.5rem;
  font: inherit;
  font-size: 0.75rem;
  font-weight: 600;
  color: var(--color-amber-dark);
  background: #fff;
  border: 1px dashed var(--color-line);
  border-radius: 999px;
  cursor: pointer;
}

.add-row td {
  background: var(--color-bg, #faf8f4);
}

.add {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
}

.add input {
  font: inherit;
  font-size: 0.85rem;
  padding: 0.4rem 0.6rem;
  border: 1px solid var(--color-line);
  border-radius: 8px;
}

.add-label {
  flex: 1;
  min-width: 10rem;
}

.add-amount {
  width: 7rem;
}

.primary {
  padding: 0.45rem 1.1rem;
  font: inherit;
  font-size: 0.85rem;
  font-weight: 700;
  color: var(--color-ink);
  background: var(--color-amber);
  border: none;
  border-radius: 8px;
  cursor: pointer;
}
</style>
