/**
 * The decisions behind the Calendar tab's month grid, kept out of the view
 * so they can be tested without a browser.
 *
 * Shapes in: `mine` is the worker's interests/assignments, each tagged with
 * `kind` ('assignment' | 'interest') and carrying `shift` and `shift_id`;
 * `open` is a list of shifts (what GET /shifts returns — the ones this
 * worker is allowed to see) they haven't applied to.
 */

const pad2 = (n) => String(n).padStart(2, '0')

/**
 * The LOCAL calendar day a timestamp falls on, as 'YYYY-MM-DD'. The API
 * sends instants as UTC ISO strings, and slicing the first ten characters
 * of one gives the UTC date — so a shift starting at 01:00 in Vienna
 * (23:00Z the day before) landed in the previous day's cell.
 */
export function localDateKey(iso) {
  const d = new Date(iso)
  return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`
}

const endOf = (shift) => new Date(shift.ends_at ?? shift.starts_at)

/**
 * Shifts the worker could still take: not already applied to or assigned
 * (those are "mine"), not cancelled, and not over. Whether they may SEE a
 * shift at all (branch, qualification) is already decided by the server.
 */
export function openShiftsFor(shifts, mine, now = new Date()) {
  const committed = new Set(mine.map((item) => item.shift_id))
  return shifts.filter((s) => !committed.has(s.id) && s.status !== 'cancelled' && endOf(s) > now)
}

const isConfirmed = (item) => item.kind === 'assignment' && item.status === 'confirmed'

/**
 * The "All / Confirmed / Pending / Open" pills. The first three are about
 * the worker's own shifts (open shifts are hidden for Confirmed/Pending —
 * they're neither); "Open" is the reverse.
 */
export function applyFilter(mine, open, filter) {
  switch (filter) {
    case 'confirmed':
      return { mine: mine.filter(isConfirmed), open: [] }
    case 'pending':
      return { mine: mine.filter((i) => !isConfirmed(i)), open: [] }
    case 'open':
      return { mine: [], open }
    default:
      return { mine, open }
  }
}

/** { 'YYYY-MM-DD': { mine: [...], open: [...] } }, soonest first within a day. */
export function groupByDay(mine, open) {
  const days = {}
  const add = (iso, bucket, value) => {
    if (!iso) return
    const key = localDateKey(iso)
    if (!days[key]) days[key] = { mine: [], open: [] }
    days[key][bucket].push(value)
  }
  for (const item of mine) add(item.shift?.starts_at, 'mine', item)
  for (const shift of open) add(shift.starts_at, 'open', shift)

  const byStart = (a, b) => new Date(a.shift?.starts_at ?? a.starts_at) - new Date(b.shift?.starts_at ?? b.starts_at)
  for (const day of Object.values(days)) {
    day.mine.sort(byStart)
    day.open.sort(byStart)
  }
  return days
}

/**
 * The cell's colour. A confirmed shift of the worker's wins over anything
 * else on that day; any other shift of theirs (awaiting their confirmation,
 * or an interest nobody has decided on) is "pending"; a day with only open
 * shifts is just marked, not filled — nothing has been decided for them.
 */
export function dayTone(day) {
  if (!day) return 'none'
  if (day.mine.some(isConfirmed)) return 'confirmed'
  if (day.mine.length > 0) return 'pending'
  if (day.open.length > 0) return 'open'
  return 'none'
}

/**
 * Which day the panel below the grid shows when the worker hasn't picked
 * one — so the screen answers "what's on?" the moment it opens, instead of
 * waiting for a tap. In the viewed month: the first day that has anything
 * from today on, or, if everything there is already past (or it's an earlier
 * month), the most recent such day. null when the month has nothing.
 */
export function defaultDay(dayMap, year, month, todayKey) {
  const prefix = `${year}-${pad2(month + 1)}-`
  const keys = Object.keys(dayMap)
    .filter((key) => key.startsWith(prefix) && dayMap[key].mine.length + dayMap[key].open.length > 0)
    .sort()
  if (keys.length === 0) return null
  return keys.find((key) => key >= todayKey) ?? keys[keys.length - 1]
}
