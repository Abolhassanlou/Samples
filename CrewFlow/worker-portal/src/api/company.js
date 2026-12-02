import client from '@/api/client'

/** The company's branding: { display_name, logo_url, … } — any signed-in company user may read it. */
export function fetchCompanyProfile() {
  return client.get('admin/company-profile').then((r) => r.data.data)
}

/**
 * The logo needs the sign-in token, so a plain <img src> cannot load it: fetch it and hand
 * back an object URL (null when the company has none).
 */
export async function fetchCompanyLogoUrl() {
  try {
    const response = await client.get('admin/company-profile/logo', { responseType: 'blob' })
    return URL.createObjectURL(response.data)
  } catch {
    return null
  }
}
