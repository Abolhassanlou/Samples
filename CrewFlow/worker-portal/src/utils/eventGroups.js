// Shifts that belong to an event are shown as ONE card for the event — not one per day
// and per group — and open into a list of its days. A shift with no event stays a card
// of its own.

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
      const day = { key, heading: formatDayHeading(shiftOf(entry).starts_at), entries: [] }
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
  const b = formatFullDate(group.last)
  return a === b ? a : `${a} – ${b}`
}
