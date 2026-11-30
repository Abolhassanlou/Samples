/**
 * Wording for a worker's `work_authorization_change` — the record the
 * Employee module keeps when a worker changes a CONFIRMED passport/permit
 * type or expiry date, which sends the status back to "pending". Shape:
 * { at: ISO time, previous: { status, type, expiry_date: 'YYYY-MM-DD' } },
 * where `previous` is what the admin last confirmed. null when nothing is
 * waiting on a change.
 *
 * Dates in `previous` are read by their parts, never new Date('YYYY-MM-DD'),
 * which parses as UTC midnight and shows the previous day west of UTC.
 */

const STATUS_LABELS = {
  pending: 'Pending',
  valid: 'Valid',
  expired: 'Expired',
  not_required: 'Not required',
  rejected: 'Rejected',
}

const dayFormat = { day: 'numeric', month: 'short', year: 'numeric' }

function formatDateOnly(ymd, locale) {
  const [y, m, d] = ymd.slice(0, 10).split('-').map(Number)
  return new Date(y, m - 1, d).toLocaleDateString(locale, dayFormat)
}

/**
 * { when, before } or null. `when` is the day the worker changed it;
 * `before` reads like "Rot-Weiß-Rot Karte, expires 23 Oct 2026 (was Valid)".
 */
export function describeWorkAuthorizationChange(change, locale = undefined) {
  if (!change || !change.at) return null

  const previous = change.previous ?? {}
  const parts = []
  parts.push(previous.type && String(previous.type).trim() ? previous.type : 'no type on file')
  parts.push(previous.expiry_date ? `expires ${formatDateOnly(previous.expiry_date, locale)}` : 'no expiry date')

  const was = STATUS_LABELS[previous.status] ?? previous.status
  return {
    when: new Date(change.at).toLocaleDateString(locale, dayFormat),
    before: `${parts.join(', ')}${was ? ` (was ${was})` : ''}`,
  }
}
