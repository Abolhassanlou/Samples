import client from '@/api/client'

// Files of an event (instructions, photos, a plan …). Admins always see them; a worker once confirmed.
export const fetchEventFiles = (eventId) => client.get(`events/${eventId}/files`).then((r) => r.data.data)

// `name` is the title the workers read in their list; empty = the file's own name.
export function uploadEventFile(eventId, file, name = '') {
  const body = new FormData()
  body.append('file', file)
  if (name && name.trim()) body.append('name', name.trim())
  return client.post(`events/${eventId}/files`, body).then((r) => r.data.data)
}

export const renameEventFile = (eventId, fileId, name) =>
  client.post(`events/${eventId}/files/${fileId}`, { name }).then((r) => r.data.data)

export const deleteEventFile = (eventId, fileId) => client.delete(`events/${eventId}/files/${fileId}`)

async function fetchBlob(eventId, fileId) {
  const response = await client.get(`events/${eventId}/files/${fileId}/download`, { responseType: 'blob' })
  return window.URL.createObjectURL(new Blob([response.data], { type: response.headers['content-type'] }))
}

/** The endpoint needs the Bearer token, so a plain link cannot be used (same as the worker documents). */
export async function downloadEventFile(eventId, file) {
  const url = await fetchBlob(eventId, file.id)
  const link = document.createElement('a')
  link.href = url
  link.download = file.name
  document.body.appendChild(link)
  link.click()
  link.remove()
  window.URL.revokeObjectURL(url)
}

/** Opens a photo or PDF in a new tab instead of saving it. */
export async function viewEventFile(eventId, file) {
  window.open(await fetchBlob(eventId, file.id), '_blank')
}
