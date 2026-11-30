// The days of an event. The admin describes them once — one day, a run of days, or
// a weekly pattern — and gets a list of concrete days to check before saving.
// Dates are handled as plain 'YYYY-MM-DD' strings and built from local parts, never
// through `new Date('YYYY-MM-DD')` (which is UTC and slips a day in some zones).

const pad = (n) => String(n).padStart(2, '0')

function parseDay(value) {
  const [y, m, d] = value.split('-').map(Number)
  return new Date(y, m - 1, d)
}

export function dayKey(date) {
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
}

export function nextDay(key) {
  return addDays(key, 1)
}

export function addDays(key, n) {
  const d = parseDay(key)
  d.setDate(d.getDate() + n)
  return dayKey(d)
}

/** Whole days from one 'YYYY-MM-DD' to another (negative when `to` is earlier). */
export function daysBetween(from, to) {
  const a = parseDay(from)
  const b = parseDay(to)
  return Math.round((Date.UTC(b.getFullYear(), b.getMonth(), b.getDate()) - Date.UTC(a.getFullYear(), a.getMonth(), a.getDate())) / 86400000)
}

/** 'YYYY-MM-DDTHH:mm' — what the API takes and what a datetime-local input holds. */
export function stamp(day, time) {
  return `${day}T${time}`
}

/**
 * The days an event covers: every day from `from` to `to` (just `from` when `to` is
 * empty), and — when `repeatUntil` is set — the same run again each following week
 * up to that date. Capped at 366 days, the most the API takes for one event.
 */
export function blockDates({ from, to, repeatUntil }) {
  if (!from) return []
  const last = to && to >= from ? to : from

  const block = []
  for (let key = from; key <= last && block.length < 366; key = addDays(key, 1)) block.push(key)

  const out = [...block]
  if (repeatUntil) {
    for (let week = 1; out.length < 366; week++) {
      const shifted = block.map((d) => addDays(d, 7 * week)).filter((d) => d <= repeatUntil)
      if (shifted.length === 0) break
      out.push(...shifted)
    }
  }

  return out.slice(0, 366)
}

/** A blank group of workers for an event: who, when, how many, pay. */
export function blankGroup(overrides = {}) {
  return {
    key: Math.random().toString(36).slice(2),
    name: '', // the group's label in the shift title — the role's name when a role is picked
    roleId: null, // the company role (shift_roles) this group is for, if one was picked
    start: '',
    end: '',
    endEdited: false, // the end time copies the start until typed by hand
    endOffset: null, // days from the event day to the end day; null = automatic (see endDays)
    quantity: 1,
    rate: '',
    qualification_ids: [],
    ...overrides,
  }
}

/**
 * How many days after the event day a group ends. Unless the admin picked the end date
 * by hand it is automatic: the same day, or the next day when the end time is not
 * after the start (21:00 → 03:00).
 */
export function endDays(g) {
  if (g.endOffset !== null && g.endOffset !== undefined) return g.endOffset
  return g.end && g.start && g.end <= g.start ? 1 : 0
}

const isBlank = (g) => !g.shiftIds && !g.roleId && !g.start && !g.end && !g.name.trim() && (g.rate === '' || g.rate === null) && g.qualification_ids.length === 0

/**
 * The groups that count: a group left completely empty (added, then its times wiped) is
 * ignored as long as another group has something in it.
 */
export function usableGroups(groups) {
  const filled = groups.filter((g) => !isBlank(g))
  return filled.length ? filled : groups
}

/**
 * What is still missing in the groups, in words ('' when they are complete). A group is
 * finished when it has times, people, and ends after it starts. An end time equal to the
 * start only counts once it was chosen on purpose (a full 24 hours) — while it is the
 * untouched copy of the start the group is not finished yet.
 */
export function groupsProblem(groups) {
  if (groups.length === 0) return 'Add at least one role with its hours.'

  const list = usableGroups(groups)
  for (const [i, g] of list.entries()) {
    const who = list.length > 1 ? `Role ${i + 1}${g.name.trim() ? ` (${g.name.trim()})` : ''}` : 'The role'
    if (!g.start || !g.end) return `${who}: set the start and end time.`
    if (!(g.quantity >= 1)) return `${who}: it needs at least 1 person.`
    const days = endDays(g)
    if (days < 0 || (days === 0 && g.end <= g.start)) {
      return `${who}: the end must be after the start — for a night shift pick a later End date.`
    }
    if (days > 0 && g.end === g.start && !g.endEdited && g.endOffset == null) {
      return `${who}: set the end time (same time as the start, on a later End date, means a full day).`
    }
  }
  return ''
}

export const groupsAreValid = (groups) => groupsProblem(groups) === ''

/**
 * The API entries: one shift for every day x group. A group ends `endDays` days after
 * its day, so a night shift (or a 24 hour one) ends on a later date. With more than
 * one group each shift is titled "<event> – <group>" so the workers can tell them apart.
 */
export function toShiftPayload(dates, groups, { eventTitle, rateType, note = '' }) {
  const out = []

  for (const date of dates) {
    for (const g of usableGroups(groups)) {
      const entry = {
        starts_at: stamp(date, g.start),
        ends_at: stamp(addDays(date, endDays(g)), g.end),
        quantity_needed: g.quantity,
        qualification_ids: g.qualification_ids,
      }

      const name = g.name.trim()
      if (name) entry.title = `${eventTitle} – ${name}`
      if (g.roleId) entry.shift_role_id = g.roleId
      if (note && note.trim()) entry.description = note.trim()

      if (g.rate !== '' && g.rate !== null) entry[rateType === 'hourly' ? 'hourly_rate' : 'fixed_amount'] = g.rate
      out.push(entry)
    }
  }

  return out
}

// ---------------------------------------------------------------------------
// The days of an event as one editable block, and the changes an edit amounts to.
//
// block = { days: ['YYYY-MM-DD'], all: [every day the dates describe],
//           groups: [the hours every day uses], overrides: { date: [that day's own groups] },
//           notes: { date: that day's own description (empty = the event's) },
//           open: '' | date (which hours the editor shows) }
// A group made from an existing shift remembers it: group.shiftIds = { date: shiftId }.
// ---------------------------------------------------------------------------

export function blankBlock() {
  return { key: Math.random().toString(36).slice(2), days: [], all: [], groups: [blankGroup()], overrides: {}, notes: {}, open: '' }
}

export const groupsOf = (block, date) => usableGroups(block.overrides[date] || block.groups)

/** The block with a new list of days; a day that left loses the hours it had of its own. */
export function withDays(block, days) {
  const overrides = Object.fromEntries(Object.entries(block.overrides).filter(([date]) => days.includes(date)))
  const notes = Object.fromEntries(Object.entries(block.notes || {}).filter(([date]) => days.includes(date)))
  return { ...block, days, overrides, notes, open: days.includes(block.open) ? block.open : '' }
}

const localDay = (iso) => dayKey(new Date(iso))
const localTime = (iso) => {
  const d = new Date(iso)
  return `${pad(d.getHours())}:${pad(d.getMinutes())}`
}
const rateOf = (shift) => {
  const v = shift.rate_type === 'hourly' ? shift.hourly_rate : shift.fixed_amount
  return v === null || v === undefined || v === '' ? '' : String(Number(v))
}

function groupSignature(g) {
  return [g.name, g.roleId || '', g.start, g.end, endDays(g), g.quantity, g.rate === '' ? '' : Number(g.rate), [...g.qualification_ids].sort().join('.')].join('|')
}

/**
 * The block an existing event amounts to: its days, the hours most days share, and the
 * days that differ (kept as their own). `requirements` maps shift id -> qualification ids.
 */
export function blockFromShifts(shifts, requirements, eventTitle, eventDescription = '') {
  const live = shifts.filter((s) => s.status !== 'cancelled').sort((a, b) => new Date(a.starts_at) - new Date(b.starts_at) || a.id - b.id)

  const perDay = new Map()
  for (const s of live) {
    const date = localDay(s.starts_at)
    const own = s.title.startsWith(eventTitle) ? s.title.slice(eventTitle.length).replace(/^\s*[–-]\s*/, '') : ''
    const start = localTime(s.starts_at)
    const end = localTime(s.ends_at)
    const real = daysBetween(date, localDay(s.ends_at))
    const g = blankGroup({
      name: own,
      roleId: s.shift_role_id ?? null,
      rawTitle: s.title.startsWith(eventTitle) ? '' : s.title, // a title that is not "<event> – <group>" stays as it is
      start,
      end,
      endEdited: true,
      endOffset: real === (end <= start ? 1 : 0) ? null : real,
      quantity: s.quantity_needed,
      rate: rateOf(s),
      qualification_ids: [...(requirements[s.id] || [])],
      shiftIds: { [date]: s.id },
    })
    if (!perDay.has(date)) perDay.set(date, [])
    perDay.get(date).push(g)
  }

  const days = [...perDay.keys()].sort()
  for (const date of days) perDay.get(date).sort((a, b) => groupSignature(a).localeCompare(groupSignature(b)))

  // The hours most days have are the shared ones; the rest are days of their own.
  const daySig = (date) => perDay.get(date).map(groupSignature).join('#')
  const counts = new Map()
  for (const date of days) counts.set(daySig(date), (counts.get(daySig(date)) || 0) + 1)
  let sharedSig = null
  for (const date of days) if (sharedSig === null || counts.get(daySig(date)) > counts.get(sharedSig)) sharedSig = daySig(date)

  const sharedDays = days.filter((d) => daySig(d) === sharedSig)
  const groups = perDay.get(sharedDays[0]).map((g, k) => ({
    ...g,
    shiftIds: Object.fromEntries(sharedDays.map((d) => [d, perDay.get(d)[k].shiftIds[d]])),
  }))
  const overrides = Object.fromEntries(days.filter((d) => daySig(d) !== sharedSig).map((d) => [d, perDay.get(d)]))

  // A day whose shifts carry a text of their own (not the event's) keeps it as that day's notes.
  const notes = {}
  const eventText = (eventDescription || '').trim()
  for (const date of days) {
    const own = live
      .filter((s) => localDay(s.starts_at) === date)
      .map((s) => (s.description || '').trim())
      .find((text) => text && text !== eventText)
    if (own) notes[date] = own
  }

  return { key: 'event', days, all: days, groups: groups.length ? groups : [blankGroup()], overrides, notes, open: '' }
}

/**
 * What saving the block does to the event's shifts: `updates` (only the fields that
 * differ, plus qualifications to add/remove), `creates` (new shifts, API entries) and
 * `cancels` (shift ids no group points at any more).
 * `requirementRows` maps shift id -> [{ id, qualification_id }].
 */
export function planChanges(block, shifts, requirementRows, { eventTitle, rateType, eventDescription = '' }) {
  const live = shifts.filter((s) => s.status !== 'cancelled')
  const byId = new Map(live.map((s) => [s.id, s]))
  const used = new Set()
  const updates = []
  const creates = []

  for (const date of block.days) {
    for (const g of groupsOf(block, date)) {
      const id = g.shiftIds?.[date]
      const startsAt = stamp(date, g.start)
      const endsAt = stamp(addDays(date, endDays(g)), g.end)
      const name = g.name.trim()
      const title = name ? `${eventTitle} – ${name}` : g.rawTitle || eventTitle
      const rate = g.rate === '' || g.rate === null ? null : Number(g.rate)
      const rateField = rateType === 'hourly' ? 'hourly_rate' : 'fixed_amount'

      const note = (block.notes?.[date] || '').trim()
      const wanted = note || (eventDescription || '').trim()

      const current = id ? byId.get(id) : null
      if (!current) {
        const entry = { starts_at: startsAt, ends_at: endsAt, quantity_needed: g.quantity, qualification_ids: g.qualification_ids }
        if (note) entry.description = note
        if (name || g.rawTitle) entry.title = title
        if (g.roleId) entry.shift_role_id = g.roleId
        if (rate !== null) entry[rateField] = rate
        creates.push(entry)
        continue
      }

      used.add(id)
      const payload = {}
      if (new Date(startsAt).getTime() !== new Date(current.starts_at).getTime()) payload.starts_at = startsAt
      if (new Date(endsAt).getTime() !== new Date(current.ends_at).getTime()) payload.ends_at = endsAt
      if (g.quantity !== current.quantity_needed) payload.quantity_needed = g.quantity
      if (title !== current.title) payload.title = title
      if ((g.roleId ?? null) !== (current.shift_role_id ?? null)) payload.shift_role_id = g.roleId ?? null
      if (wanted !== (current.description || '').trim()) payload.description = wanted || null
      const before = rateOf(current)
      if ((rate === null ? '' : String(rate)) !== before) payload[rateField] = rate

      const rows = requirementRows[id] || []
      const have = rows.map((r) => r.qualification_id)
      const addQuals = g.qualification_ids.filter((q) => !have.includes(q))
      const removeQuals = rows.filter((r) => !g.qualification_ids.includes(r.qualification_id)).map((r) => r.id)

      if (Object.keys(payload).length || addQuals.length || removeQuals.length) {
        updates.push({ id, payload, addQuals, removeQuals })
      }
    }
  }

  const cancels = live.filter((s) => !used.has(s.id)).map((s) => s.id)
  return { updates, creates, cancels }
}

/** The first thing missing in a block's groups (the shared ones, then each day's own), as words. */
export function blockProblem(block) {
  const label = (date) => {
    const [y, m, d] = date.split('-').map(Number)
    return new Date(y, m - 1, d).toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' })
  }

  const shared = groupsProblem(block.groups)
  if (shared) return block.days.some((d) => !block.overrides[d]) || block.days.length === 0 ? shared : ''

  for (const date of block.days) {
    const own = block.overrides[date]
    const problem = own ? groupsProblem(own) : ''
    if (problem) return `${label(date)}: ${problem}`
  }
  return ''
}
