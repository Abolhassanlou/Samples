// Pure helpers for the Workers list: "is this worker available?" and the
// one-week view a dispatcher opens by clicking a worker. Dates are handled
// as local calendar days built from their parts — never new Date('YYYY-MM-DD'),
// which reads as UTC midnight and lands on the previous day west of UTC.

const DAY_NAMES = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday']

export function toKey(date) {
  const m = String(date.getMonth() + 1).padStart(2, '0')
  const d = String(date.getDate()).padStart(2, '0')
  return `${date.getFullYear()}-${m}-${d}`
}

export function fromKey(key) {
  const [y, m, d] = key.split('-').map(Number)
  return new Date(y, m - 1, d)
}

export function addDays(date, n) {
  return new Date(date.getFullYear(), date.getMonth(), date.getDate() + n)
}

/** The Monday on or before `date`, at local midnight. */
export function mondayOf(date) {
  const offset = (date.getDay() + 6) % 7 // Mon = 0 … Sun = 6
  return addDays(date, -offset)
}

const hhmm = (value) => (value ? value.slice(0, 5) : '')

/** 'HH:MM' → minutes since midnight (used only to order slots). */
function minutes(value) {
  const [h, m] = hhmm(value).split(':').map(Number)
  return h * 60 + m
}

/**
 * Seven days Monday → Sunday for the week starting `weekStart`.
 *
 * `available` is the union of what the directory filter treats as
 * available: dated rows for that exact date, plus the weekly template row
 * for that weekday (flagged `weekly: true` so the UI can show it lighter).
 * `booked` are the hours already committed to a shift.
 */
export function buildWeek(weekStart, { dated = [], weekly = [], booked = [] } = {}) {
  const days = []

  for (let i = 0; i < 7; i++) {
    const date = addDays(weekStart, i)
    const key = toKey(date)
    const dow = date.getDay()

    const available = [
      ...dated.filter((s) => s.date === key).map((s) => ({ start: hhmm(s.start_time), end: hhmm(s.end_time), weekly: false })),
      ...weekly.filter((s) => s.day_of_week === dow).map((s) => ({ start: hhmm(s.start_time), end: hhmm(s.end_time), weekly: true })),
    ].sort((a, b) => minutes(a.start) - minutes(b.start))

    const bookedToday = booked
      .filter((s) => s.date === key)
      .map((s) => ({ start: hhmm(s.start_time), end: hhmm(s.end_time), label: s.label || 'Shift' }))
      .sort((a, b) => minutes(a.start) - minutes(b.start))

    days.push({ key, date, dayName: DAY_NAMES[dow], available, booked: bookedToday })
  }

  return days
}

/** "5 – 11 Oct 2026", or "28 Sep – 4 Oct 2026" across a month, with the year on the end. */
export function weekLabel(weekStart, locale) {
  const end = addDays(weekStart, 6)
  const day = (d, withMonth) =>
    d.toLocaleDateString(locale, withMonth ? { day: 'numeric', month: 'short' } : { day: 'numeric' })
  const sameMonth = weekStart.getMonth() === end.getMonth()
  const year = end.getFullYear()
  return `${day(weekStart, !sameMonth)} – ${day(end, true)} ${year}`
}

/**
 * The list's one-word status: does the worker have any availability in the
 * week containing `today` — a weekly template row, or a dated row that falls
 * inside that Monday–Sunday span? (The directory sends the template plus the
 * next two weeks of dated rows, so this week is always covered.)
 */
export function hasAvailabilityThisWeek(slots = [], today = new Date()) {
  const start = toKey(mondayOf(today))
  const end = toKey(addDays(mondayOf(today), 6))
  return slots.some((s) => !s.date || (s.date >= start && s.date <= end))
}

/**
 * Why a worker can't be put on a shift right now, or [] if they can. Mirrors
 * the same facts the "Assignable right now" filter checks, so the list can
 * flag them with one quiet marker instead of a row of badges.
 */
export function assignabilityIssues(worker) {
  const issues = []
  if (worker.status !== 'active') issues.push(`Employment: ${worker.status}`)
  if (!['valid', 'not_required'].includes(worker.work_authorization_status)) {
    issues.push(`Work authorization: ${worker.work_authorization_status}`)
  }
  if (!worker.active_contract) issues.push('No active contract')
  return issues
}
