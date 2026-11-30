<script setup>
import { nextTick, ref, watch } from 'vue'
import { confirmState, answerConfirm } from '@/utils/confirm'

const cancelButton = ref(null)

// Focus lands on Cancel, so a stray Enter never confirms a delete.
watch(
  () => confirmState.open,
  async (open) => {
    if (open) {
      await nextTick()
      cancelButton.value?.focus()
    }
  },
)
</script>

<template>
  <Teleport to="body">
    <div v-if="confirmState.open" class="confirm-backdrop" @click.self="answerConfirm(false)" @keydown.esc="answerConfirm(false)">
      <div class="confirm-box" role="alertdialog" aria-modal="true" :aria-label="confirmState.title">
        <h2 class="confirm-title">{{ confirmState.title }}</h2>
        <p v-if="confirmState.message" class="confirm-message">{{ confirmState.message }}</p>
        <div class="confirm-actions">
          <button ref="cancelButton" type="button" class="confirm-cancel" @click="answerConfirm(false)">Cancel</button>
          <button type="button" class="confirm-ok" :class="{ 'confirm-ok--danger': confirmState.danger }" @click="answerConfirm(true)">
            {{ confirmState.confirmLabel }}
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.confirm-backdrop {
  position: fixed;
  inset: 0;
  z-index: 1000;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 1rem;
  background: rgba(20, 24, 31, 0.45);
}

.confirm-box {
  width: min(440px, 100%);
  padding: 1.4rem 1.5rem;
  border-radius: 12px;
  background: #fff;
  box-shadow: 0 18px 48px rgba(0, 0, 0, 0.25);
}

.confirm-title {
  margin: 0 0 0.5rem;
  font-size: 1.1rem;
}

.confirm-message {
  margin: 0 0 1.2rem;
  font-size: 0.9rem;
  line-height: 1.45;
  color: #475569;
}

.confirm-actions {
  display: flex;
  justify-content: flex-end;
  gap: 0.6rem;
}

.confirm-cancel,
.confirm-ok {
  padding: 0.5rem 1rem;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #fff;
  font: inherit;
  font-weight: 700;
  cursor: pointer;
}

.confirm-ok {
  border-color: #1f2937;
  background: #1f2937;
  color: #fff;
}

.confirm-ok.confirm-ok--danger {
  border-color: #b4402f;
  background: #b4402f;
}
</style>
