import client from '@/api/client'

export function fetchEvents() {
  return client.get('events').then((r) => r.data.data)
}

export function fetchEvent(id) {
  return client.get(`events/${id}`).then((r) => r.data.data)
}

/** The event's shifts, one per day, in date order. */
export function fetchEventShifts(id) {
  return client.get(`events/${id}/shifts`).then((r) => r.data.data)
}

/**
 * payload: { title, branch_id, description?, location_address?, requires_contract?,
 *   visibility?, quantity_needed?, rate_type?, hourly_rate?, fixed_amount?,
 *   shifts: [{ starts_at, ends_at, quantity_needed? }] }
 * A new event is a draft unless visibility says otherwise.
 */
export function createEvent(payload) {
  return client.post('events', payload).then((r) => r.data.data)
}

export function updateEvent(id, payload) {
  return client.put(`events/${id}`, payload).then((r) => r.data.data)
}

/** More days for an event that exists. payload: { shifts: [...], quantity_needed?, ... } */
export function addEventShifts(id, payload) {
  return client.post(`events/${id}/shifts`, payload).then((r) => r.data.data)
}

/** Cancels every shift still going to happen; assigned workers are emailed. */
export function cancelEvent(id) {
  return client.post(`events/${id}/cancel`).then((r) => r.data.data)
}

/** Only a draft can be deleted. */
export function deleteEvent(id) {
  return client.delete(`events/${id}`)
}
