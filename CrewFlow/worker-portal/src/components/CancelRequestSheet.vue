<script setup>
// "I can't come": a confirmed worker asks the company to take them off a shift. A reason is picked
// from a short list (sick, family emergency …) or written in; the request goes to the company, which
// approves or rejects it — until then the worker is still expected to work.
import { ref, computed, watch } from 'vue'
import { requestCancellation } from '@/api/shifts'

const props = defineProps({
  item: { type: Object, default: null }, // the assignment ({ id, shift, ... }) or null (closed)
})
const emit = defineEmits(['close', 'sent'])

const REASONS = [
  { key: 'sick', label: "I'm sick" },
  { key: 'family', label: 'Family emergency' },
  { key: 'transport', label: 'Transport problem' },
  { key: 'conflict', label: 'Schedule conflict' },
  { key: 'other', label: 'Other' },
]

const reason = ref('')
const note = ref('')
const busy = ref(false)
const error = ref('')

// A fresh form every time the sheet opens.
watch(
  () => props.item,
  () => {
    reason.value = ''
    note.value = ''
    error.value = ''
    busy.value = false
  },
)

const chosen = computed(() => REASONS.find((r) => r.key === reason.value) || null)
const canSend = computed(() => !!chosen.value && (reason.value !== 'other' || note.value.trim() !== '') && !busy.value)

// What the company reads: "I'm sick — back pain, doctor says rest" (the note is optional except for "Other").
const text = computed(() => {
  const extra = note.value.trim()
  const base = chosen.value ? chosen.value.label : ''
  return (reason.value === 'other' ? extra : extra ? `${base} — ${extra}` : base).slice(0, 500)
})

async function send() {
  if (!canSend.value) return
  busy.value = true
  error.value = ''
  try {
    await requestCancellation(props.item.id, text.value)
    emit('sent', props.item)
  } catch (e) {
    error.value = e.response?.data?.message || 'Could not send the request. Please try again.'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div v-if="item" class="overlay" @click.self="emit('close')">
    <div class="sheet" role="dialog" aria-modal="true" aria-label="Cancel my shift">
      <div class="head">
        <h2 class="title">I can't come</h2>
        <button type="button" class="close" aria-label="Close" @click="emit('close')">✕</button>
      </div>
      <p class="shift">{{ item.shift?.title }}</p>
      <p class="info">Your request goes to the company. Until they approve it, you are still expected to work.</p>

      <p class="label">Why?</p>
      <div class="reasons" role="radiogroup">
        <button
          v-for="r in REASONS"
          :key="r.key"
          type="button"
          class="reason"
          :class="{ 'reason--on': reason === r.key }"
          role="radio"
          :aria-checked="reason === r.key"
          @click="reason = r.key"
        >
          {{ r.label }}
        </button>
      </div>

      <label class="note-label" for="cancel-note">{{ reason === 'other' ? 'Please write the reason' : 'Add a note (optional)' }}</label>
      <textarea id="cancel-note" v-model="note" class="note" rows="3" maxlength="400" placeholder="Write here…" />

      <p v-if="error" class="error" role="alert">{{ error }}</p>

      <button type="button" class="send" :disabled="!canSend" @click="send">{{ busy ? 'Sending…' : 'Send request' }}</button>
    </div>
  </div>
</template>

<style scoped>
.overlay {
  position: fixed;
  inset: 0;
  z-index: 40; /* above every other sheet */
  display: flex;
  align-items: flex-end;
  background: rgba(28, 37, 48, 0.5);
}

.sheet {
  width: 100%;
  max-height: 90vh;
  overflow-y: auto;
  padding: 1.25rem 1.25rem calc(1.5rem + env(safe-area-inset-bottom));
  background: var(--color-paper);
  border-radius: 16px 16px 0 0;
}

.head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 0.75rem;
}

.title {
  margin: 0;
  font-family: var(--font-display);
  font-size: 1.15rem;
  font-weight: 700;
  color: var(--color-ink);
}

.close {
  flex-shrink: 0;
  width: 30px;
  height: 30px;
  border: none;
  border-radius: 50%;
  background: rgba(74, 90, 106, 0.12);
  color: var(--color-slate);
  cursor: pointer;
}

.shift {
  margin: 0.3rem 0 0;
  font-weight: 700;
  color: var(--color-ink);
}

.info {
  margin: 0.4rem 0 1rem;
  font-size: 0.85rem;
  color: var(--color-slate);
}

.label,
.note-label {
  display: block;
  margin: 0 0 0.45rem;
  font-size: 0.72rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.05em;
  color: var(--color-slate);
}

.reasons {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
  margin-bottom: 1rem;
}

.reason {
  padding: 0.55rem 0.9rem;
  border: 1px solid var(--color-line);
  border-radius: 999px;
  background: #fff;
  font: inherit;
  font-size: 0.88rem;
  color: var(--color-ink);
  cursor: pointer;
}

.reason--on {
  border-color: var(--color-amber);
  background: rgba(224, 151, 58, 0.18);
  font-weight: 700;
}

.note {
  display: block;
  width: 100%;
  box-sizing: border-box;
  padding: 0.7rem 0.8rem;
  border: 1px solid var(--color-line);
  border-radius: 10px;
  background: #fff;
  font: inherit;
  font-size: 1rem; /* 16px: phones do not zoom into the field */
  color: var(--color-ink);
  resize: vertical;
}

.error {
  margin: 0.75rem 0 0;
  padding: 0.6rem 0.8rem;
  border: 1px solid rgba(181, 83, 63, 0.25);
  border-radius: 8px;
  background: rgba(181, 83, 63, 0.08);
  font-size: 0.85rem;
  color: var(--color-danger);
}

.send {
  width: 100%;
  margin-top: 1rem;
  padding: 0.8rem;
  border: none;
  border-radius: 12px;
  background: var(--color-danger);
  color: #fff;
  font: inherit;
  font-size: 1rem;
  font-weight: 700;
  cursor: pointer;
}

.send:disabled {
  opacity: 0.45;
  cursor: default;
}
</style>
