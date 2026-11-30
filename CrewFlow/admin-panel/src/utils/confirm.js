// One "Are you sure?" box for the whole admin panel. `askConfirm()` opens it and gives
// back a promise: true for the confirm button, false for Cancel / Esc / a click outside.
// The box itself is <ConfirmDialog /> — rendered once on a page.
import { reactive } from 'vue'

export const confirmState = reactive({
  open: false,
  title: '',
  message: '',
  confirmLabel: 'Yes, delete',
  danger: true,
  resolve: null,
})

export function askConfirm({ title, message = '', confirmLabel = 'Yes, delete', danger = true }) {
  // A second box asked while one is open answers the first one "no".
  confirmState.resolve?.(false)

  return new Promise((resolve) => {
    Object.assign(confirmState, { open: true, title, message, confirmLabel, danger, resolve })
  })
}

export function answerConfirm(value) {
  const resolve = confirmState.resolve
  confirmState.open = false
  confirmState.resolve = null
  resolve?.(value)
}
