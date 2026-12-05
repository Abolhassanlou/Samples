// The state of the worker's hours, shared by every place that shows a shift of theirs (the day sheet in
// Jobs, the shift details in Jobs / Home / Calendar): one list from the server, kept per assignment, so
// ten shifts on screen do not mean ten requests. { [assignment_id]: row of GET work-confirmations }
import { reactive } from 'vue'
import { fetchWorkConfirmations } from '@/api/workConfirmations'
import { useAuthStore } from '@/stores/auth'

export const workHours = reactive({ rows: {}, list: [], token: null })

let inflight = null

export function refreshWorkHours() {
  const token = useAuthStore().token
  // Another worker signed in on this device: never show the previous one's hours.
  if (workHours.token !== token) {
    workHours.rows = {}
    workHours.list = []
    workHours.token = token
  }
  if (!token) return Promise.resolve()
  if (!inflight) {
    inflight = fetchWorkConfirmations()
      .then((list) => {
        const rows = {}
        for (const row of list) rows[row.assignment_id] = row
        workHours.rows = rows
        workHours.list = list // the server's order: what needs the worker first
      })
      .catch(() => {})
      .finally(() => {
        inflight = null
      })
  }
  return inflight
}
