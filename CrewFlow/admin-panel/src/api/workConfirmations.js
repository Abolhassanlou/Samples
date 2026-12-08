import client from '@/api/client'

/**
 * The hours workers handed in. status: 'submitted' (waiting for approval, default) | 'approved'.
 * [{ id, worker_name, event_title, shift_title, scheduled_starts_at, scheduled_ends_at,
 *    started_at, ended_at, break_minutes, hours, submitted_*, file_extension, admin_note, reviewed_at }]
 */
export function fetchWorkConfirmations(status = 'submitted') {
  return client.get('work-confirmations/review', { params: { status } }).then((r) => r.data.data)
}

// Confirmed shifts that started where the worker handed in nothing.
// [{ assignment_id, worker_id, worker_name, event_title, shift_title, scheduled_starts_at, scheduled_ends_at }]
export function fetchMissingWorkHours() {
  return client.get('work-confirmations/missing').then((r) => r.data.data)
}

// The company enters the hours itself for such a shift and approves them in one go.
export function enterWorkHours(assignmentId, payload) {
  return client.post(`assignments/${assignmentId}/work-confirmation/enter`, payload).then((r) => r.data.data)
}

// Approves the hours — pass started_at / ended_at / break_minutes to correct them first.
export function approveWorkConfirmation(id, payload) {
  return client.post(`work-confirmations/${id}/approve`, payload).then((r) => r.data.data)
}

// Corrects hours that were already approved (same payload as approve). The worker's pay and the client's pending bill follow.
export function correctApprovedHours(id, payload) {
  return client.post(`work-confirmations/${id}/correct`, payload).then((r) => r.data.data)
}

// The file (signed by the client) needs the Bearer token: fetch it as a blob and open it in a new tab.
export async function openWorkConfirmationFile(id) {
  const response = await client.get(`work-confirmations/${id}/file`, { responseType: 'blob' })
  const url = window.URL.createObjectURL(response.data)
  const link = document.createElement('a')
  link.href = url
  link.target = '_blank'
  link.rel = 'noopener'
  document.body.appendChild(link)
  link.click()
  link.remove()
  setTimeout(() => window.URL.revokeObjectURL(url), 60000)
}

// The small accounting: one month of approved shifts with their costs (hourly / fixed / transport / extra).
// month = 'YYYY-MM' (empty: this month, or the latest with data). -> { month, months, rows, totals }
export function fetchWorkCosts(month) {
  return client.get('work-costs', { params: month ? { month } : {} }).then((r) => r.data.data)
}

// An extra cost (bonus, ...) on an approved shift: payload { label, amount }.
export function addWorkCost(workLogId, payload) {
  return client.post(`work-logs/${workLogId}/costs`, payload).then((r) => r.data.data)
}

// Sets the pay of one approved shift by hand: { rate (€ per hour), fixed_amount, transport_amount } — each optional, any mix.
export function setWorkPay(workLogId, payload) {
  return client.post(`work-logs/${workLogId}/pay`, payload).then((r) => r.data.data)
}

// The same pay for many approved shifts at once (a whole role): { work_log_ids, rate?, fixed_amount?, transport_amount?, only_missing? }
// -> { updated, skipped }
export function setWorkPayForMany(payload) {
  return client.post('work-logs/bulk-pay', payload).then((r) => r.data.data)
}

export function deleteWorkCost(costId) {
  return client.delete(`work-log-costs/${costId}`).then((r) => r.data)
}

// One month as an Excel file (the token is needed, so it is fetched as a blob). group: 'worker' | 'event'
export async function downloadWorkCostsExcel(month, group) {
  const response = await client.get('work-costs/export', { params: { month, group }, responseType: 'blob' })
  const url = window.URL.createObjectURL(response.data)
  const link = document.createElement('a')
  link.href = url
  link.download = `accounting-${month}-by-${group}.xlsx`
  document.body.appendChild(link)
  link.click()
  link.remove()
  setTimeout(() => window.URL.revokeObjectURL(url), 60000)
}

// The company's accounting settings: { currency, export_columns, available_columns: [{ key, label, locked }] }
export function fetchAccountingSettings() {
  return client.get('accounting-settings').then((r) => r.data.data)
}

// Needs the permission settings.manage. payload: { currency: 'EUR', export_columns: ['date', 'worker', ...] }
export function saveAccountingSettings(payload) {
  return client.put('accounting-settings', payload).then((r) => r.data.data)
}
