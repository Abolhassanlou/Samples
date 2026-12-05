// Where an event happens: three kinds, and what each one needs.
//   on_site        an address; the worker goes there by themselves
//   meeting_point  an address, and everybody meets first at another address and time
//   online         a link (and a few words of instructions)
// The form keeps all of it in one flat object; these helpers turn it into what the API takes.

export const PLACE_KINDS = {
  on_site: { label: 'Address — workers go there by themselves', short: 'On site' },
  meeting_point: { label: 'Address + meeting point — everybody meets first', short: 'Meeting point' },
  online: { label: 'Online — a link', short: 'Online' },
}

export function blankPlace() {
  return {
    location_type: 'on_site',
    location_address: '',
    meeting_address: '',
    meeting_mode: 'before', // 'before' = N minutes before the start, 'at' = an exact time of day
    meeting_minutes_before: 30,
    meeting_time: '',
    online_link: '',
    online_instructions: '',
  }
}

/** The place fields of an existing event, in the shape of the form. */
export function placeFromEvent(event) {
  const timed = Boolean(event.meeting_time)
  return {
    location_type: event.location_type || 'on_site',
    location_address: event.location_address || '',
    meeting_address: event.meeting_address || '',
    meeting_mode: timed ? 'at' : 'before',
    meeting_minutes_before: event.meeting_minutes_before ?? 30,
    meeting_time: event.meeting_time || '',
    online_link: event.online_link || '',
    online_instructions: event.online_instructions || '',
  }
}

/** What the API takes: only what the chosen kind of place uses (the rest is sent empty, so it is cleared). */
export function placePayload(f) {
  const type = f.location_type || 'on_site'
  const meeting = type === 'meeting_point'
  const at = meeting && f.meeting_mode === 'at'

  return {
    location_type: type,
    location_address: f.location_address?.trim() || null,
    meeting_address: meeting ? f.meeting_address?.trim() || null : null,
    meeting_minutes_before: meeting && !at && f.meeting_minutes_before !== '' ? Number(f.meeting_minutes_before) : null,
    meeting_time: at ? f.meeting_time || null : null,
    online_link: type === 'online' ? f.online_link?.trim() || null : null,
    online_instructions: type === 'online' ? f.online_instructions?.trim() || null : null,
  }
}

const KEYS = ['location_type', 'location_address', 'meeting_address', 'meeting_minutes_before', 'meeting_time', 'online_link', 'online_instructions']

/** True when the form's place differs from the event's. */
export function placeChanged(f, event) {
  const now = placePayload(f)
  return KEYS.some((k) => (now[k] ?? null) !== ((k === 'location_type' ? event[k] || 'on_site' : event[k]) ?? null))
}

/** What is still missing, in words ('' when the place is complete). */
export function placeProblem(f, { requireAddress = true } = {}) {
  const type = f.location_type || 'on_site'

  if (type !== 'online' && requireAddress && !f.location_address?.trim()) return 'Enter the address of the event.'
  if (type === 'meeting_point') {
    if (!f.meeting_address?.trim()) return 'Where does everybody meet? Enter the meeting address.'
    if (f.meeting_mode === 'at' && !f.meeting_time) return 'At what time does everybody meet?'
    if (f.meeting_mode !== 'at' && (f.meeting_minutes_before === '' || f.meeting_minutes_before === null || Number(f.meeting_minutes_before) < 0)) {
      return 'How many minutes before the start does everybody meet?'
    }
  }
  if (type === 'online') {
    if (!f.online_link?.trim()) return 'Enter the link to the online event.'
    if (!/^https?:\/\//i.test(f.online_link.trim())) return 'The link must start with http:// or https://.'
  }
  return ''
}
