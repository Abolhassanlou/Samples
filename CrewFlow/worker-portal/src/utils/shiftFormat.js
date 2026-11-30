/**
 * How a shift's date/time and pay read in the worker-portal. Shared by the
 * Jobs tab's cards and AvailableShiftSheet (which Jobs and Calendar both
 * open), so a shift can't read one way in a list and another in its detail.
 */

export function formatDateRange(shift) {
  if (!shift?.starts_at) return ''
  const start = new Date(shift.starts_at)
  const end = shift.ends_at ? new Date(shift.ends_at) : null
  const dateFmt = { month: 'short', day: 'numeric' }
  const timeFmt = { hour: '2-digit', minute: '2-digit' }
  const datePart = start.toLocaleDateString(undefined, dateFmt)
  const startTime = start.toLocaleTimeString(undefined, timeFmt)
  const endTime = end ? end.toLocaleTimeString(undefined, timeFmt) : ''
  return endTime ? `${datePart}, ${startTime} – ${endTime}` : `${datePart}, ${startTime}`
}

export function rateLabel(shift) {
  if (shift.rate_type === 'hourly' && shift.hourly_rate) return `€${shift.hourly_rate}/hr`
  if (shift.rate_type === 'fixed' && shift.fixed_amount) return `€${shift.fixed_amount} fixed`
  return ''
}
