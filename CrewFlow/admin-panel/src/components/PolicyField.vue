<script setup>
// Qualification policy: a dropdown plus an ⓘ that explains every option
// (and lets you pick one from the explanation). `compact` = short labels for
// table cells.
import { ref, onBeforeUnmount } from 'vue'
import { POLICIES, POLICY_NOTE } from '@/utils/qualificationPolicy'

const props = defineProps({
  modelValue: { type: String, default: 'strict' },
  compact: { type: Boolean, default: false },
  disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue', 'change'])

const open = ref(false)
const root = ref(null)
const pop = ref(null)
const infoBtn = ref(null)
const popStyle = ref({})

function choose(value) {
  if (value !== props.modelValue) {
    emit('update:modelValue', value)
    emit('change', value)
  }
}

function onOutside(event) {
  if (root.value?.contains(event.target) || pop.value?.contains(event.target)) return
  close()
}
// The list is teleported to <body> (a table cell would clip it), so it is
// placed from the ⓘ button's position and closed when the page moves.
function place() {
  const r = infoBtn.value.getBoundingClientRect()
  const width = Math.min(304, window.innerWidth - 16)
  const left = Math.max(8, Math.min(r.left, window.innerWidth - width - 8))
  popStyle.value = { top: `${r.bottom + 6}px`, left: `${left}px`, width: `${width}px` }
}
function onKey(event) {
  if (event.key === 'Escape') close()
}
function toggle() {
  open.value = !open.value
  if (open.value) {
    place()
    document.addEventListener('mousedown', onOutside)
    document.addEventListener('keydown', onKey)
    window.addEventListener('scroll', close, true)
    window.addEventListener('resize', close)
  } else {
    close()
  }
}
function close() {
  open.value = false
  document.removeEventListener('mousedown', onOutside)
  document.removeEventListener('keydown', onKey)
  window.removeEventListener('scroll', close, true)
  window.removeEventListener('resize', close)
}
onBeforeUnmount(close)
</script>

<template>
  <span ref="root" class="policy-field" :class="{ 'policy-field--form': !compact }">
    <select
      class="policy-select"
      :class="compact ? 'policy-select--compact' : 'policy-select--form'"
      :value="modelValue"
      :disabled="disabled"
      aria-label="Qualification policy"
      @change="choose($event.target.value)"
    >
      <option v-for="p in POLICIES" :key="p.value" :value="p.value">{{ compact ? p.label : p.long }}</option>
    </select>
    <button
      ref="infoBtn"
      type="button"
      class="policy-info"
      :aria-expanded="open"
      aria-label="What do these options mean?"
      title="What do these options mean?"
      @click="toggle"
    >i</button>

    <Teleport to="body">
    <div v-if="open" ref="pop" class="policy-pop" :style="popStyle" role="dialog" aria-label="Qualification policy options">
      <button
        v-for="p in POLICIES"
        :key="p.value"
        type="button"
        class="policy-opt"
        :class="{ 'policy-opt--current': p.value === modelValue }"
        @click="choose(p.value); close()"
      >
        <span class="policy-opt-name">{{ p.label }}<em v-if="p.value === modelValue"> · current</em></span>
        <span class="policy-opt-help">{{ p.help }}</span>
      </button>
      <p class="policy-note">{{ POLICY_NOTE }}</p>
    </div>
    </Teleport>
  </span>
</template>

<style scoped>
.policy-field {
  position: relative;
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  max-width: 100%;
}

.policy-field--form {
  display: flex;
  width: 100%;
}

.policy-select--form {
  flex: 1;
  min-width: 0;
  box-sizing: border-box;
  padding: 0.5rem 0.65rem;
  border: 1px solid var(--color-line);
  border-radius: 6px;
  font: inherit;
  font-size: 0.9rem;
  background: #fff;
}

.policy-select--form:focus-visible {
  border-color: var(--color-amber);
  box-shadow: 0 0 0 3px rgba(224, 151, 58, 0.25);
  outline: none;
}

.policy-select--compact {
  font-size: 0.8rem;
  font-weight: 600;
  padding: 0.28rem 0.45rem;
  border: 1px solid var(--color-line);
  border-radius: 6px;
  background: #fff;
  color: var(--color-ink);
  cursor: pointer;
}

.policy-info {
  flex-shrink: 0;
  width: 1.15rem;
  height: 1.15rem;
  padding: 0;
  border-radius: 50%;
  border: 1px solid var(--color-slate);
  background: #fff;
  color: var(--color-slate);
  font-size: 0.7rem;
  font-weight: 700;
  font-family: Georgia, serif;
  font-style: italic;
  line-height: 1;
  cursor: pointer;
}

.policy-info:hover,
.policy-info[aria-expanded='true'] {
  background: var(--color-slate);
  color: #fff;
}

.policy-pop {
  position: fixed;
  z-index: 1000;
  padding: 0.5rem;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 10px;
  box-shadow: 0 8px 24px rgba(28, 37, 48, 0.16);
  text-align: left;
  white-space: normal;
}

.policy-opt {
  display: block;
  width: 100%;
  padding: 0.5rem 0.6rem;
  background: none;
  border: 1px solid transparent;
  border-radius: 8px;
  text-align: left;
  cursor: pointer;
}

.policy-opt:hover {
  background: var(--color-paper);
}

.policy-opt--current {
  border-color: var(--color-amber);
  background: rgba(224, 151, 58, 0.1);
}

.policy-opt-name {
  display: block;
  font-size: 0.85rem;
  font-weight: 700;
  color: var(--color-ink);
}

.policy-opt-name em {
  font-weight: 500;
  font-style: normal;
  color: var(--color-slate);
}

.policy-opt-help {
  display: block;
  margin-top: 0.15rem;
  font-size: 0.78rem;
  font-weight: 400;
  color: var(--color-slate);
  line-height: 1.35;
}

.policy-note {
  margin: 0.35rem 0.6rem 0.2rem;
  font-size: 0.74rem;
  color: var(--color-slate);
  font-style: italic;
}
</style>
