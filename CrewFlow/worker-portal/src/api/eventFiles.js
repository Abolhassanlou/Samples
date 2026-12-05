import client from '@/api/client'

/**
 * The documents of a job (route plan, parking info, instructions …) — only for a worker whose place
 * on it is confirmed: [{ id, name, extension, mime, size, is_image }]. `name` is the title the company gave.
 */
export const fetchEventFiles = (eventId) => client.get(`events/${eventId}/files`).then((r) => r.data.data)

async function blobUrl(eventId, file) {
  const response = await client.get(`events/${eventId}/files/${file.id}/download`, { responseType: 'blob' })
  return window.URL.createObjectURL(new Blob([response.data], { type: response.headers['content-type'] }))
}

const saveName = (file) => (file.extension && !file.name.toLowerCase().endsWith(`.${file.extension}`) ? `${file.name}.${file.extension}` : file.name)

/**
 * Opens a photo or PDF in a new tab (the tab is opened first, in the tap itself, so the phone's popup
 * blocker lets it through), anything else is saved. The endpoint needs the Bearer token, so a plain link cannot be used.
 */
export async function openEventFile(eventId, file) {
  const viewable = file.is_image || file.mime === 'application/pdf'
  const tab = viewable ? window.open('', '_blank') : null
  try {
    const url = await blobUrl(eventId, file)
    if (tab) {
      tab.location.href = url
      return
    }
    const link = document.createElement('a')
    link.href = url
    link.download = saveName(file)
    document.body.appendChild(link)
    link.click()
    link.remove()
    window.URL.revokeObjectURL(url)
  } catch (error) {
    tab?.close()
    throw error
  }
}
