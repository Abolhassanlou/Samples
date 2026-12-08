<script setup>
// "Your company" on the dashboard: name, phone, address — and the company code, which only the platform can change.
import { ref, computed, onMounted } from 'vue'
import { useAuthStore } from '@/stores/auth'
import { fetchCompanyProfile, saveCompanyProfile } from '@/api/companyProfile'

const auth = useAuthStore()
const canEdit = computed(() => auth.can('settings.manage'))

const FIELDS = ['display_name', 'phone', 'address']

const loading = ref(true)
const loadError = ref('')
const saving = ref(false)
const message = ref('')
const errorMessage = ref('')

const saved = ref({ display_name: '', phone: '', address: '' }) // what the server has
const form = ref({ display_name: '', phone: '', address: '' })

function apply(data) {
  const next = {}
  FIELDS.forEach((f) => (next[f] = data[f] || ''))
  saved.value = next
  form.value = { ...next }
}

onMounted(async () => {
  try {
    apply(await fetchCompanyProfile())
  } catch (e) {
    loadError.value = e.response?.data?.message || 'Could not load the company details.'
  } finally {
    loading.value = false
  }
})

const dirty = computed(() => FIELDS.some((f) => form.value[f] !== saved.value[f]))

async function save() {
  if (!form.value.display_name.trim()) {
    errorMessage.value = 'The company name is required.'
    return
  }
  saving.value = true
  message.value = ''
  errorMessage.value = ''
  try {
    apply(await saveCompanyProfile({ ...form.value, display_name: form.value.display_name.trim() }))
    message.value = 'Saved.'
  } catch (e) {
    const errors = e.response?.data?.errors
    errorMessage.value = (errors && Object.values(errors)[0]?.[0]) || e.response?.data?.message || 'Could not save the company details.'
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <section class="panel">
    <h2 class="panel-title">Your company</h2>
    <p v-if="loading" class="note">Loading…</p>
    <p v-else-if="loadError" class="error-text" role="alert">{{ loadError }}</p>

    <template v-else>
      <p v-if="canEdit" class="panel-sublead">The company's own phone and address. Each branch can have its own below; a branch without one shows these.</p>

      <div class="grid">
        <label class="field field--wide">
          <span class="label">Company name</span>
          <input v-model="form.display_name" class="input" type="text" maxlength="255" :disabled="!canEdit" placeholder="Your company name" />
        </label>

        <label class="field">
          <span class="label">Phone number</span>
          <input v-model="form.phone" class="input" type="tel" maxlength="20" :disabled="!canEdit" placeholder="+49 …" />
        </label>

        <div class="field">
          <span class="label">Company code</span>
          <span class="code">{{ auth.companyCode }}</span>
          <span class="lock">🔒 Only the platform can change it — it is also your web address and what workers type to log in.</span>
        </div>

        <label class="field field--wide">
          <span class="label">Address</span>
          <input v-model="form.address" class="input" type="text" maxlength="255" :disabled="!canEdit" placeholder="Street and number, postal code, city" />
        </label>
      </div>

      <div v-if="canEdit" class="actions">
        <button v-if="dirty" type="button" class="primary" :disabled="saving" @click="save">{{ saving ? 'Saving…' : 'Save' }}</button>
        <span v-if="message && !dirty" class="ok">{{ message }}</span>
        <span v-if="errorMessage" class="error-text" role="alert">{{ errorMessage }}</span>
      </div>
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

.grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 0.9rem 1.2rem;
  margin-top: 0.8rem;
}

.field {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  min-width: 0;
}

.field--wide {
  grid-column: 1 / -1;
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

.input:disabled {
  background: transparent;
  border-color: transparent;
  padding-left: 0;
}

.code {
  padding: 0.5rem 0.65rem;
  font-family: monospace;
  font-size: 0.9rem;
  background: rgba(0, 0, 0, 0.04);
  border-radius: 8px;
}

.lock {
  font-size: 0.74rem;
  line-height: 1.4;
  color: var(--color-slate);
}

.actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 1rem;
  margin-top: 1.1rem;
}

.primary {
  padding: 0.5rem 1.3rem;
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

@media (max-width: 560px) {
  .grid {
    grid-template-columns: 1fr;
  }
}
</style>
