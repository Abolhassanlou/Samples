<script setup>
// "Branches" on the dashboard: every branch has its own phone and address. A worker sees (and calls) the phone of
// their own branch in the app; a branch without a phone shows the company's.
import { ref, onMounted } from 'vue'
import { fetchBranches } from '@/api/workers'
import { createBranch, updateBranch } from '@/api/companyProfile'

const FIELDS = ['name', 'city', 'phone', 'address']

const loading = ref(true)
const loadError = ref('')
const rows = ref([]) // { key, id, is_main, form, saved, saving, error, ok }

let counter = 0
const toRow = (branch) => {
  const values = {}
  FIELDS.forEach((f) => (values[f] = branch?.[f] || ''))
  return {
    key: branch?.id ?? `new-${++counter}`,
    id: branch?.id ?? null,
    is_main: !!branch?.is_main,
    form: { ...values },
    saved: { ...values },
    saving: false,
    error: '',
    ok: false,
  }
}

onMounted(async () => {
  try {
    const branches = await fetchBranches()
    rows.value = branches.filter((b) => b.is_active !== false).map(toRow)
  } catch (e) {
    loadError.value = e.response?.data?.message || 'Could not load the branches.'
  } finally {
    loading.value = false
  }
})

const isDirty = (row) => !row.id || FIELDS.some((f) => row.form[f] !== row.saved[f])

function addBranch() {
  rows.value.push(toRow(null))
}

function removeDraft(row) {
  rows.value = rows.value.filter((r) => r !== row)
}

async function save(row) {
  if (!row.form.name.trim()) {
    row.error = 'The branch needs a name.'
    return
  }
  row.saving = true
  row.error = ''
  row.ok = false
  try {
    const payload = { ...row.form, name: row.form.name.trim() }
    const data = row.id ? await updateBranch(row.id, payload) : await createBranch(payload)
    const fresh = toRow(data)
    Object.assign(row, { key: row.key, id: fresh.id, is_main: fresh.is_main, form: fresh.form, saved: fresh.saved, ok: true })
  } catch (e) {
    const errors = e.response?.data?.errors
    row.error = (errors && Object.values(errors)[0]?.[0]) || e.response?.data?.message || 'Could not save the branch.'
  } finally {
    row.saving = false
  }
}
</script>

<template>
  <section class="panel">
    <h2 class="panel-title">Branches</h2>
    <p class="panel-sublead">
      Give every branch its own phone and address. A worker sees the phone of their own branch in the app and calls that one.
      A branch without a phone shows the company's.
    </p>

    <p v-if="loading" class="note">Loading…</p>
    <p v-else-if="loadError" class="error-text" role="alert">{{ loadError }}</p>

    <template v-else>
      <div v-for="row in rows" :key="row.key" class="branch">
        <div class="branch-head">
          <span class="branch-name">{{ row.saved.name || 'New branch' }}</span>
          <span v-if="row.is_main" class="tag">Main</span>
        </div>

        <div class="grid">
          <label class="field">
            <span class="label">Branch name</span>
            <input v-model="row.form.name" class="input" type="text" maxlength="255" />
          </label>
          <label class="field">
            <span class="label">Phone number</span>
            <input v-model="row.form.phone" class="input" type="tel" maxlength="30" placeholder="+49 …" />
          </label>
          <label class="field">
            <span class="label">City</span>
            <input v-model="row.form.city" class="input" type="text" maxlength="255" />
          </label>
          <label class="field">
            <span class="label">Address</span>
            <input v-model="row.form.address" class="input" type="text" maxlength="255" placeholder="Street and number, postal code" />
          </label>
        </div>

        <div class="actions">
          <button v-if="isDirty(row)" type="button" class="primary" :disabled="row.saving" @click="save(row)">
            {{ row.saving ? 'Saving…' : row.id ? 'Save' : 'Add this branch' }}
          </button>
          <button v-if="!row.id" type="button" class="link" @click="removeDraft(row)">Cancel</button>
          <span v-if="row.ok && !isDirty(row)" class="ok">Saved.</span>
          <span v-if="row.error" class="error-text" role="alert">{{ row.error }}</span>
        </div>
      </div>

      <button type="button" class="link link--add" @click="addBranch">+ Add a branch</button>
    </template>
  </section>
</template>

<style scoped>
.panel {
  max-width: 700px;
  margin-bottom: 1.5rem;
  padding: 1.5rem;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 10px;
}

.panel-title {
  margin: 0 0 0.3rem;
  font-family: var(--font-display);
  font-size: 1.02rem;
  font-weight: 700;
}

.panel-sublead {
  margin: 0 0 1rem;
  font-size: 0.83rem;
  line-height: 1.5;
  color: var(--color-slate);
}

.note {
  font-size: 0.85rem;
  color: var(--color-slate);
}

.branch {
  margin-bottom: 0.9rem;
  padding: 0.9rem 1rem;
  border: 1px solid var(--color-line);
  border-radius: 8px;
}

.branch-head {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  margin-bottom: 0.7rem;
}

.branch-name {
  font-size: 0.92rem;
  font-weight: 700;
  color: var(--color-ink);
}

.tag {
  padding: 0.1rem 0.5rem;
  font-size: 0.7rem;
  font-weight: 700;
  color: var(--color-amber-dark);
  background: rgba(224, 151, 58, 0.18);
  border-radius: 999px;
}

.grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 0.8rem 1.2rem;
}

.field {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  min-width: 0;
}

.label {
  font-size: 0.78rem;
  font-weight: 600;
  color: var(--color-slate);
}

.input {
  padding: 0.5rem 0.65rem;
  font: inherit;
  font-size: 0.9rem;
  color: var(--color-ink);
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 8px;
}

.actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 1rem;
  margin-top: 0.8rem;
}

.actions:empty {
  display: none;
}

.primary {
  padding: 0.45rem 1.2rem;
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

.link--add {
  margin-top: 0.2rem;
}

.ok {
  font-size: 0.85rem;
  color: var(--color-green);
}

.error-text {
  font-size: 0.85rem;
  color: var(--color-danger);
}

@media (max-width: 560px) {
  .grid {
    grid-template-columns: 1fr;
  }
}
</style>
