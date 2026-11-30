import client from '@/api/client'

// Every call answers with the whole picture, day by day:
// { days: [{ date, workers: [{id, name, status, team_id}], teams: [{id, name, capacity,
//   leader_id, note, chat_conversation_id, members: [{id, name}]}] }] }
const base = (eventId) => `events/${eventId}/teams`

export const fetchTeams = (eventId) => client.get(base(eventId)).then((r) => r.data.data)

export const createTeam = (eventId, payload) => client.post(base(eventId), payload).then((r) => r.data.data)

export const updateTeam = (eventId, teamId, payload) => client.put(`${base(eventId)}/${teamId}`, payload).then((r) => r.data.data)

export const deleteTeam = (eventId, teamId) => client.delete(`${base(eventId)}/${teamId}`).then((r) => r.data.data)

export const addTeamMember = (eventId, teamId, workerId) =>
  client.post(`${base(eventId)}/${teamId}/members`, { worker_id: workerId }).then((r) => r.data.data)

export const removeTeamMember = (eventId, teamId, workerId) =>
  client.delete(`${base(eventId)}/${teamId}/members/${workerId}`).then((r) => r.data.data)

/** Rebuild one day as teams of at most `size`. */
export const splitDay = (eventId, date, size) => client.post(`${base(eventId)}/split`, { date, size }).then((r) => r.data.data)

/** Reuse one day's teams on other days. */
export const copyTeams = (eventId, fromDate, toDates) =>
  client.post(`${base(eventId)}/copy`, { from_date: fromDate, to_dates: toDates }).then((r) => r.data.data)
