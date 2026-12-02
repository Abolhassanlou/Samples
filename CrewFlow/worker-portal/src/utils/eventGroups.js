// Shifts that belong to an event are grouped by event (groupByEvent) and then split into one
// entry per DAY (splitByDay) — the Jobs list shows a card for every day, and a day opens into
// its own page. A shift with no event stays a card of its own.

const pad = (n) => String(n).padStart(2, '0')

/** 'YYYY-MM-DD' in the worker's own time zone (never via new Date('YYYY-MM-DD')). */
export function localDayKey(iso) {
  const d = new Date(iso)
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}

/** 19.10.2026 (the worker's locale decides the order and separators). */
export function formatFullDate(iso) {
  return new Date(iso).toLocaleDateString(undefined, { day: '2-digit', month: '2-digit', year: 'numeric' })
}

export function formatTime(iso) {
  return new Date(iso).toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' })
}

/** "FR" — the weekday on its own, upper case, without the abbreviation dot some locales add. */
export function formatWeekday(iso) {
  return new Date(iso).toLocaleDateString(undefined, { weekday: 'short' }).replace(/\./g, '').toUpperCase()
}

/** True when a shift ends on a later calendar day than it starts (a night shift). */
export function endsNextDay(shift) {
  return localDayKey(shift.ends_at) !== localDayKey(shift.starts_at)
}

/** "17:00 – 03:00" — with "+1" after the end when it falls on the next day ("+21" when it is 21 days later). */
export function formatHours(shift) {
  const later = Math.round(
    (Date.UTC(...localDayKey(shift.ends_at).split('-').map((n, i) => (i === 1 ? n - 1 : +n))) -
      Date.UTC(...localDayKey(shift.starts_at).split('-').map((n, i) => (i === 1 ? n - 1 : +n)))) /
      86400000,
  )
  return `${formatTime(shift.starts_at)} – ${formatTime(shift.ends_at)}${later > 0 ? ` +${later}` : ''}`
}

/** "Mon 19 Oct" */
export function formatDayHeading(iso) {
  return new Date(iso).toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' })
}

/**
 * The group's name inside an event: the shift is titled "<event> – <group>", so what
 * follows the event's title. Empty when the shift is just the event itself.
 */
export function groupName(shift, eventTitle) {
  const title = shift?.title || ''
  if (!eventTitle || !title.startsWith(eventTitle)) return ''
  return title.slice(eventTitle.length).replace(/^\s*[–-]\s*/, '')
}

/**
 * entries: shifts, or anything holding one (pass `shiftOf` to get at it). Returns the list
 * in order of first appearance: { type: 'single', key, entry } for a shift without an
 * event, { type: 'event', key, eventId, title, entries (by start), first, last, dayCount,
 * location, description } for an event.
 */
export function groupByEvent(entries, shiftOf = (e) => e) {
  const out = []
  const byEvent = new Map()

  for (const entry of entries) {
    const shift = shiftOf(entry)

    if (!shift?.event_id) {
      out.push({ type: 'single', key: `s-${entry.kind ?? ''}${entry.id ?? shift?.id}`, entry })
      continue
    }

    let group = byEvent.get(shift.event_id)
    if (!group) {
      group = {
        type: 'event',
        key: `e-${shift.event_id}`,
        eventId: shift.event_id,
        title: shift.event?.title || shift.title,
        entries: [],
      }
      byEvent.set(shift.event_id, group)
      out.push(group)
    }
    group.entries.push(entry)
  }

  for (const group of byEvent.values()) {
    group.entries.sort((a, b) => shiftOf(a).starts_at.localeCompare(shiftOf(b).starts_at))
    const shifts = group.entries.map(shiftOf)

    group.first = shifts[0].starts_at
    group.last = shifts.reduce((latest, s) => (s.ends_at > latest ? s.ends_at : latest), shifts[0].ends_at)
    // The date of the last shift's START. A night shift ends the next morning, and that must not
    // stretch the event's dates ("18.12 – 01.01" for shifts on the 18th and the 31st).
    group.lastStart = shifts.reduce((latest, s) => (s.starts_at > latest ? s.starts_at : latest), shifts[0].starts_at)
    group.dayCount = new Set(shifts.map((s) => localDayKey(s.starts_at))).size
    group.location = shifts.find((s) => s.location_address)?.location_address || ''
    // The event's own text; a day's own notes are on the day (see byDay).
    group.description = shifts[0].event?.description ?? shifts.find((s) => s.description)?.description ?? ''
  }

  return out
}

/** The entries of an event grouped by day, for the list inside its sheet. */
export function byDay(group, shiftOf = (e) => e) {
  const days = []
  const index = new Map()

  for (const entry of group.entries) {
    const key = localDayKey(shiftOf(entry).starts_at)
    if (!index.has(key)) {
      const startsAt = shiftOf(entry).starts_at
      const day = { key, heading: formatDayHeading(startsAt), weekday: formatWeekday(startsAt), date: formatFullDate(startsAt), entries: [] }
      index.set(key, day)
      days.push(day)
    }
    index.get(key).entries.push(entry)
  }

  // A day with notes of its own (different from the event's text) shows them inside the day.
  const eventText = (group.description || '').trim()
  for (const day of days) {
    const own = day.entries.map((e) => (shiftOf(e).description || '').trim()).find((text) => text && text !== eventText)
    day.note = own || ''
  }

  return days
}

/** "19.10.2026 – 21.10.2026", or just the date for a one-day event. */
export function eventDates(group) {
  const a = formatFullDate(group.first)
  const b = formatFullDate(group.lastStart || group.last)
  return a === b ? a : `${a} – ${b}`
}

/** Whole calendar days from today to the day of `iso` (0 = today, 1 = tomorrow, negative = already started). */
export function daysUntil(iso, now = new Date()) {
  const toUtc = (d) => Date.UTC(d.getFullYear(), d.getMonth(), d.getDate())
  return Math.round((toUtc(new Date(iso)) - toUtc(now)) / 86400000)
}

/**
 * A shift is over when its end has passed. A very long shift (more than 24 hours — e.g. one entered
 * for a whole stretch of days) is judged by the day it STARTED instead: once that day is behind us
 * it counts as done.
 */
export function isShiftOver(shift, now = new Date()) {
  if (!shift?.ends_at) return false
  if (new Date(shift.ends_at) < now) return true
  const longShift = new Date(shift.ends_at) - new Date(shift.starts_at) > 24 * 3600 * 1000
  return longShift && daysUntil(shift.starts_at, now) < 0
}

/** "Today", "Tomorrow", "in 17 days" — or "Started" when the day has begun in an earlier day. */
export function untilLabel(iso, now = new Date()) {
  const n = daysUntil(iso, now)
  if (n < 0) return 'Started'
  if (n === 0) return 'Today'
  if (n === 1) return 'Tomorrow'
  return `in ${n} days`
}

/** Calendar days from the first date to the second, both counted (same day = 1). */
export function daySpan(firstIso, lastIso) {
  const toUtc = (iso) => {
    const [y, m, d] = localDayKey(iso).split('-').map(Number)
    return Date.UTC(y, m - 1, d)
  }
  return Math.round((toUtc(lastIso) - toUtc(firstIso)) / 86400000) + 1
}

/** {lat, lng} of the first shift that has a place on the map, else null. */
export function coordsOf(shifts) {
  for (const shift of shifts) {
    if (shift?.location_lat == null || shift?.location_lng == null) continue
    const lat = Number(shift.location_lat)
    const lng = Number(shift.location_lng)
    if (Number.isFinite(lat) && Number.isFinite(lng) && (lat !== 0 || lng !== 0)) return { lat, lng }
  }
  return null
}

/**
 * The result of groupByEvent(), with every event cut into one entry per day. A day keeps the
 * shape of an event group (so the cards read it the same way) but holds one day only:
 *   key '<event key>-<YYYY-MM-DD>', dayKey, weekday, date, note, dayCount 1, coords,
 *   dayNumber / eventOpenDays — "day 2 of 14" of the days in THIS list — and eventSpan, the
 *   calendar days from the event's first to its last day.
 * A shift without an event passes through unchanged.
 */
export function splitByDay(groups, shiftOf = (e) => e) {
  const out = []

  for (const group of groups) {
    if (group.type !== 'event') {
      out.push(group)
      continue
    }

    const days = byDay(group, shiftOf)
    const span = daySpan(group.first, group.lastStart || group.last)

    days.forEach((day, index) => {
      const shifts = day.entries.map(shiftOf)
      out.push({
        ...group,
        key: `${group.key}-${day.key}`,
        eventKey: group.key,
        dayKey: day.key,
        weekday: day.weekday,
        date: day.date,
        note: day.note,
        entries: day.entries,
        first: shifts[0].starts_at,
        last: shifts.reduce((latest, s) => (s.ends_at > latest ? s.ends_at : latest), shifts[0].ends_at),
        lastStart: shifts.reduce((latest, s) => (s.starts_at > latest ? s.starts_at : latest), shifts[0].starts_at),
        dayCount: 1,
        location: shifts.find((s) => s.location_address)?.location_address || group.location,
        coords: coordsOf(shifts),
        dayNumber: index + 1,
        eventOpenDays: days.length,
        eventSpan: span,
      })
    })
  }

  return out
}
