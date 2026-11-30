// Display helpers for contracts. The API sends raw codes
// (assignment_notice, pending_signature …) — show people words instead.

export const CONTRACT_TYPES = {
  employment_contract: 'Echter Dienstvertrag',
  free_service_contract: 'Freier Dienstvertrag',
  work_contract: 'Werkvertrag',
  assignment_notice: 'Überlassungsmitteilung',
}

export const WORK_TIME_MODELS = {
  full_time: 'Vollzeit',
  part_time: 'Teilzeit',
  casual: 'Fallweise Beschäftigung',
}

export const CONTRACT_STATUSES = {
  draft: 'Draft',
  pending_signature: 'Pending signature',
  active: 'Active',
  expired: 'Expired',
  terminated: 'Terminated',
  cancelled: 'Cancelled',
}

const humanize = (code) => {
  const text = String(code ?? '').replace(/_/g, ' ').trim()
  return text ? text.charAt(0).toUpperCase() + text.slice(1) : ''
}

export const contractTypeLabel = (code) => CONTRACT_TYPES[code] || humanize(code)
export const workTimeLabel = (code) => WORK_TIME_MODELS[code] || humanize(code)
export const contractStatusLabel = (code) => CONTRACT_STATUSES[code] || humanize(code)

const pad = (n) => String(n).padStart(2, '0')

/**
 * Calendar day ("YYYY-MM-DD") of an API date. A plain date is used as-is.
 * A full timestamp (older backend: "2026-10-05T22:00:00.000000Z" = local
 * midnight of the 6th in Berlin) is converted to the viewer's local day —
 * slicing the first 10 characters would show the wrong day.
 */
export function dateOnly(value) {
  if (!value) return ''
  const text = String(value)
  if (/^\d{4}-\d{2}-\d{2}$/.test(text)) return text
  const d = new Date(text)
  if (Number.isNaN(d.getTime())) return text.slice(0, 10)
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']

/** "6 Oct 2026" — never goes through Date for a plain YYYY-MM-DD. */
export function formatDay(value) {
  const day = dateOnly(value)
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(day)
  if (!m) return day
  return `${Number(m[3])} ${MONTHS[Number(m[2]) - 1]} ${m[1]}`
}
