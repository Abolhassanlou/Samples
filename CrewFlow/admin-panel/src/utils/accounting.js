// The company's accounting settings on the front end: the currency used for every amount in Accounting.
// Loaded once (and again after the settings page saves).
import { reactive } from 'vue'
import { fetchAccountingSettings } from '@/api/workConfirmations'

export const accounting = reactive({ currency: 'EUR', loaded: false })

let pending = null

export function loadAccounting(force = false) {
  if (accounting.loaded && !force) return Promise.resolve(accounting)
  if (pending) return pending
  pending = fetchAccountingSettings()
    .then((data) => {
      accounting.currency = data.currency || 'EUR'
      accounting.loaded = true
      return accounting
    })
    .catch(() => accounting) // keep the default (EUR) if it cannot be read
    .finally(() => {
      pending = null
    })
  return pending
}

export function setCurrency(code) {
  accounting.currency = code
  accounting.loaded = true
}

function formatter(currency) {
  try {
    return new Intl.NumberFormat(undefined, { style: 'currency', currency, minimumFractionDigits: 2, maximumFractionDigits: 2 })
  } catch {
    return null
  }
}

/** 1234.5 -> "1.234,50 €" (or "€1,234.50" — whatever the browser's language uses) */
export function formatMoney(value, currency = accounting.currency) {
  const f = formatter(currency)
  const n = Number(value || 0)
  return f ? f.format(n) : `${n.toFixed(2)} ${currency}`
}

/** "€", "CHF", "$" … */
export function currencySymbol(currency = accounting.currency) {
  const f = formatter(currency)
  return f?.formatToParts(0).find((p) => p.type === 'currency')?.value || currency
}
