// Links and the small map for a job's place. No map library and no key: the map is the
// ordinary embeddable page of a maps service, shown in a frame. Coordinates are used when the
// shift has them, otherwise the address is searched.

function place({ lat, lng, address }) {
  if (lat != null && lng != null) return `${lat},${lng}`
  return (address || '').trim()
}

/** The src of the map frame, or '' when there is nothing to show. */
export function mapEmbedUrl(where) {
  const q = place(where)
  return q ? `https://maps.google.com/maps?q=${encodeURIComponent(q)}&z=15&output=embed` : ''
}

/** A link that opens the place in the maps app on the phone, or '' when there is none. */
export function mapOpenUrl(where) {
  const q = place(where)
  return q ? `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(q)}` : ''
}
