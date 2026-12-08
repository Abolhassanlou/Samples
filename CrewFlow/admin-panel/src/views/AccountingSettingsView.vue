<script setup>
// Accounting settings: the currency used for every amount in Accounting, and which columns the Excel export has.
import { ref, computed, onMounted } from 'vue'
import AppShell from '@/components/layout/AppShell.vue'
import { fetchAccountingSettings, saveAccountingSettings } from '@/api/workConfirmations'
import { setCurrency, formatMoney } from '@/utils/accounting'

const CURRENCIES = ['EUR', 'CHF', 'USD', 'GBP', 'PLN', 'CZK', 'HUF', 'RON', 'SEK', 'DKK', 'NOK', 'TRY', 'AED']

const loading = ref(true)
const loaded = ref(false)
const saving = ref(false)
const message = ref('')
const errorMessage = ref('')

const currency = ref('EUR')
const available = ref([]) // [{ key, label, locked }]
const REPORTS = [
  { key: 'worker', title: 'Excel – by worker', hint: 'The file you get with “Excel by worker”: one block per worker, with a subtotal after each.' },
  { key: 'event', title: 'Excel – by event', hint: 'The file you get with “Excel by event”: one block per event, with a subtotal after each.' },
]
const chosen = ref({ worker: [], event: [] }) // report => keys

onMounted(async () => {
  try {
    const data = await fetchAccountingSettings()
    currency.value = data.currency
    available.value = data.available_columns
    chosen.value = { worker: [...data.export_columns.worker], event: [...data.export_columns.event] }
    loaded.value = true
  } catch (e) {
    // Show what the server really said, so a missing migration or permission is visible.
    const status = e.response?.status
    const detail = e.response?.data?.message
    errorMessage.value = `Could not load the settings${status ? ` (${status})` : ''}.${detail ? ` ${detail}` : ''}`
  } finally {
    loading.value = false
  }
})

const currencyName = (code) => {
  try {
    return `${code} – ${new Intl.DisplayNames(undefined, { type: 'currency' }).of(code)}`
  } catch {
    return code
  }
}

const example = computed(() => formatMoney(1234.5, currency.value))
const allChosen = (report) => available.value.every((c) => chosen.value[report].includes(c.key))

function toggle(report, column) {
  if (column.locked) return
  const list = chosen.value[report]
  chosen.value[report] = list.includes(column.key) ? list.filter((k) => k !== column.key) : [...list, column.key]
}

function toggleAll(report) {
  chosen.value[report] = allChosen(report) ? available.value.filter((c) => c.locked).map((c) => c.key) : available.value.map((c) => c.key)
}

// Same columns for the other report, with one click.
function copyTo(from, to) {
  chosen.value[to] = [...chosen.value[from]]
}

async function save() {
  saving.value = true
  message.value = ''
  errorMessage.value = ''
  try {
    const data = await saveAccountingSettings({ currency: currency.value, export_columns: chosen.value })
    chosen.value = { worker: [...data.export_columns.worker], event: [...data.export_columns.event] }
    setCurrency(data.currency)
    message.value = 'Saved. Amounts in Accounting and the Excel export use these settings from now on.'
  } catch (e) {
    errorMessage.value =
      e.response?.status === 403 ? 'You need the permission “settings.manage” to change these settings.' : e.response?.data?.message || 'Could not save the settings.'
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <AppShell>
    <h1 class="page-title">Accounting settings</h1>
    <p class="page-lead">What you set once for the accounting of your company: the currency and what the Excel export contains.</p>

    <p v-if="loading" class="note">Loading…</p>
    <p v-else-if="!loaded" class="error-text">{{ errorMessage }}</p>

    <template v-else>
      <section class="card">
        <h2 class="card-title">Currency</h2>
        <p class="hint">Used for every amount in Accounting and in the Excel files.</p>
        <div class="row">
          <select v-model="currency" class="select">
            <option v-for="c in CURRENCIES" :key="c" :value="c">{{ currencyName(c) }}</option>
          </select>
          <span class="example">Example: <strong>{{ example }}</strong></span>
        </div>
      </section>

      <section v-for="report in REPORTS" :key="report.key" class="card">
        <h2 class="card-title">{{ report.title }}</h2>
        <p class="hint">{{ report.hint }} The order is fixed; the first column (Date) is always there, because the subtotals are written in it.</p>
        <div class="columns">
          <label v-for="c in available" :key="c.key" class="column" :class="{ 'column--locked': c.locked }">
            <input type="checkbox" :checked="chosen[report.key].includes(c.key)" :disabled="c.locked" @change="toggle(report.key, c)" />
            {{ c.label }}
          </label>
        </div>
        <div class="links">
          <button type="button" class="link" @click="toggleAll(report.key)">{{ allChosen(report.key) ? 'Only the required column' : 'Select all' }}</button>
          <button type="button" class="link" @click="copyTo(report.key, report.key === 'worker' ? 'event' : 'worker')">
            Use the same columns for {{ report.key === 'worker' ? 'the event' : 'the worker' }} file
          </button>
        </div>
      </section>

      <div class="actions">
        <button type="button" class="primary" :disabled="saving" @click="save">{{ saving ? 'Saving…' : 'Save' }}</button>
        <span v-if="message" class="ok">{{ message }}</span>
        <span v-if="errorMessage" class="error-text">{{ errorMessage }}</span>
      </div>
    </template>
  </AppShell>
</template>

<style scoped>
.page-title {
  font-family: var(--font-display);
  font-weight: 700;
  margin: 0 0 0.35rem;
}

.page-lead {
  color: var(--color-slate);
  margin: 0 0 1.6rem;
  max-width: 60ch;
}

.note {
  color: var(--color-slate);
}

.card {
  max-width: 760px;
  margin-bottom: 1.2rem;
  padding: 1.1rem 1.3rem;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 12px;
}

.card-title {
  margin: 0 0 0.3rem;
  font-family: var(--font-display);
  font-size: 1.05rem;
}

.hint {
  margin: 0 0 0.9rem;
  font-size: 0.85rem;
  color: var(--color-slate);
}

.row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 1rem;
}

.select {
  min-width: 15rem;
  padding: 0.5rem 0.7rem;
  font: inherit;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 8px;
}

.example {
  font-size: 0.9rem;
  color: var(--color-slate);
}

.columns {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(190px, 1fr));
  gap: 0.5rem 1rem;
  margin-bottom: 0.8rem;
}

.column {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  font-size: 0.9rem;
  cursor: pointer;
}

.column--locked {
  color: var(--color-slate);
  cursor: default;
}

.links {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem 1.4rem;
}

.link {
  padding: 0;
  font: inherit;
  font-size: 0.85rem;
  font-weight: 600;
  color: var(--color-amber-dark);
  background: none;
  border: none;
  cursor: pointer;
}

.actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 1rem;
  max-width: 760px;
}

.primary {
  padding: 0.55rem 1.4rem;
  font: inherit;
  font-weight: 700;
  color: var(--color-ink);
  background: var(--color-amber);
  border: none;
  border-radius: 8px;
  cursor: pointer;
}

.primary:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.ok {
  font-size: 0.85rem;
  color: var(--color-green);
}

.error-text {
  font-size: 0.85rem;
  color: var(--color-danger);
}
</style>
