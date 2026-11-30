// Presentation helpers for the "Find workers" panel — turning what
// GET /shifts/{id}/candidates returns (see the Shift module's ShiftCandidates)
// into short, readable text and the groups the panel lists. Pure, so they can
// be checked without a browser.

/** 180 → "3 h", 150 → "2 h 30 min", 45 → "45 min". */
export function formatMinutes(total) {
  const hours = Math.floor(total / 60)
  const minutes = total % 60
  if (hours === 0) return `${minutes} min`
  return minutes === 0 ? `${hours} h` : `${hours} h ${minutes} min`
}

// 'YYYY-MM-DD' as a local calendar day — never new Date('YYYY-MM-DD'), which
// reads as UTC midnight and shows the previous day west of UTC.
function dayLabel(key, locale) {
  const [y, m, d] = key.split('-').map(Number)
  return new Date(y, m - 1, d).toLocaleDateString(locale, { weekday: 'short', day: 'numeric', month: 'short' })
}

/** One free stretch: "16:00–18:00", or with its day when the shift runs over several. */
export function rangeText(range, multiDay, locale) {
  const times = `${range.start}–${range.end}`
  return multiDay ? `${dayLabel(range.date, locale)} ${times}` : times
}

/** Does the shift touch more than one calendar day? (Ending exactly at midnight doesn't count.) */
export function spansSeveralDays(shift) {
  if (!shift.starts_at || !shift.ends_at) return false
  const start = new Date(shift.starts_at)
  const lastMinute = new Date(new Date(shift.ends_at).getTime() - 60 * 1000)
  return start.toDateString() !== lastMinute.toDateString()
}

/** The availability line under a candidate's name. */
export function availabilityText(candidate, multiDay, locale) {
  if (candidate.availability === 'full') return 'Free for the whole shift'
  if (candidate.availability === 'none') return 'No availability offered for this time'

  const ranges = candidate.free_ranges.map((r) => rangeText(r, multiDay, locale)).join(', ')
  return `Free ${ranges} — ${formatMinutes(candidate.covered_minutes)} of ${formatMinutes(candidate.required_minutes)}`
}

/** The qualification line, or '' when the shift asks for none. */
export function qualificationText(candidate, requirements) {
  if (requirements.length === 0) return ''
  return candidate.qualified ? 'Qualified' : `Missing: ${candidate.missing_qualifications.join(', ')}`
}

export const STATUS_LABELS = {
  assigned: 'Assigned',
  awaiting_confirmation: 'Awaiting confirmation',
  applied: 'Applied',
}

/**
 * The panel's three blocks: ready to assign, partly free, and everyone else
 * (not free, busy elsewhere, or missing a required qualification) — the last
 * one kept collapsed so it doesn't bury the useful ones.
 */
export function groupCandidates(candidates) {
  return {
    best: candidates.filter((c) => c.match === 'best'),
    partial: candidates.filter((c) => c.match === 'partial'),
    others: candidates.filter((c) => c.match === 'unavailable' || c.match === 'unqualified'),
  }
}

/** Why the Assign button is off, for its tooltip ('' when it isn't). */
export function cannotAssignReason(candidate) {
  if (candidate.can_assign) return ''
  if (candidate.status) return 'Already on this shift'
  return "Missing a required qualification — set the shift's policy to Warn or Override to assign anyway"
}
