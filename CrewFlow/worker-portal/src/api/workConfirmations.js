import client from '@/api/client'

/**
 * Every shift the worker is confirmed on, with where its work confirmation stands:
 * [{ assignment_id, confirmation_id, state: 'todo'|'submitted'|'upcoming'|'approved',
 *    event_title, shift_title, starts_at, ends_at (planned),
 *    started_at, ended_at, break_minutes, hours (handed in / approved),
 *    corrected, admin_note, has_file, file_extension }]
 */
export function fetchWorkConfirmations() {
  return client.get('work-confirmations').then((r) => r.data.data)
}

// Hand in the real hours of a shift with the confirmation signed by the client (photo / PDF).
export function submitWorkConfirmation(assignmentId, { startedAt, endedAt, breakMinutes, file }) {
  const formData = new FormData()
  formData.append('started_at', startedAt)
  formData.append('ended_at', endedAt)
  formData.append('break_minutes', String(breakMinutes || 0))
  formData.append('file', file)
  return client
    .post(`assignments/${assignmentId}/work-confirmation`, formData, { headers: { 'Content-Type': 'multipart/form-data' } })
    .then((r) => r.data.data)
}

// The file needs the Bearer token, so it is fetched as a blob and saved through a temporary link.
export async function downloadWorkConfirmation(confirmationId, filename = 'work-confirmation') {
  const response = await client.get(`work-confirmations/${confirmationId}/file`, { responseType: 'blob' })
  const url = window.URL.createObjectURL(new Blob([response.data]))
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  document.body.appendChild(link)
  link.click()
  link.remove()
  window.URL.revokeObjectURL(url)
}

/**
 * The hours the company approved, for a period (YYYY-MM-DD … YYYY-MM-DD):
 * [{ assignment_id, work_date, event_title, shift_title, hours_worked, started_at, ended_at, break_minutes }]
 */
export function fetchWorkHours(from, to) {
  return client.get('work-hours', { params: { from, to } }).then((r) => r.data.data)
}
