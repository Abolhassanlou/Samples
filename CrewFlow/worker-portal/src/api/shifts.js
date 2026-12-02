import client from '@/api/client'

export function fetchShifts() {
  return client.get('shifts').then((r) => r.data.data)
}

export function expressInterest(shiftId, shiftPositionId = null) {
  return client
    .post(`shifts/${shiftId}/interest`, { shift_position_id: shiftPositionId })
    .then((r) => r.data.data)
}

export function withdrawInterest(shiftId) {
  return client.delete(`shifts/${shiftId}/interest`)
}

export function fetchMyInterests() {
  return client.get('my-interests').then((r) => r.data.data)
}

// A shift whose work confirmation was handed in is 'completed' on the server; for the worker's lists
// it is still a confirmed job (past work), so it keeps the status 'confirmed' and gets `completed: true`.
export function fetchMyAssignments() {
  return client.get('my-assignments').then((r) =>
    r.data.data.map((a) => (a.status === 'completed' ? { ...a, status: 'confirmed', completed: true } : a)),
  )
}

export function confirmAssignment(assignmentId) {
  return client.post(`assignments/${assignmentId}/confirm`).then((r) => r.data.data)
}

// The reason is read by the company; the backend requires one when the shift starts within 24 hours.
export function requestCancellation(assignmentId, reason = '') {
  return client.post(`assignments/${assignmentId}/cancellation-request`, { reason }).then((r) => r.data.data)
}

/**
 * The teams (a car, a crew …) the worker is in, upcoming only:
 * [{ id, event_id, date, name, note, leader_name, is_leader, chat_conversation_id,
 *    members: [{id, name}], event_title, location_address }]
 */
export function fetchMyTeams() {
  return client.get('my-teams').then((r) => r.data.data)
}
