import client from '@/api/client'

/**
 * The hours workers handed in. status: 'submitted' (waiting for approval, default) | 'approved'.
 * [{ id, worker_name, event_title, shift_title, scheduled_starts_at, scheduled_ends_at,
 *    started_at, ended_at, break_minutes, hours, submitted_*, file_extension, admin_note, reviewed_at }]
 */
export function fetchWorkConfirmations(status = 'submitted') {
  return client.get('work-confirmations/review', { params: { status } }).then((r) => r.data.data)
}

// Approves the hours — pass started_at / ended_at / break_minutes to correct them first.
export function approveWorkConfirmation(id, payload) {
  return client.post(`work-confirmations/${id}/approve`, payload).then((r) => r.data.data)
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
