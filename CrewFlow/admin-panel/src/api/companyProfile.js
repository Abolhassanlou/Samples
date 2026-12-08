import client from '@/api/client'

// The company's own profile (it already exists on the backend: the worker app reads it too):
// { display_name, logo_url, address, phone, email, website }.
export const fetchCompanyProfile = () => client.get('admin/company-profile').then((r) => r.data.data)

export const saveCompanyProfile = (payload) => client.post('admin/company-profile', payload).then((r) => r.data.data)

// Branches: { id, name, city, phone, address, is_main, is_active }. Phone / address of a branch are what a worker
// of that branch sees in the app; a branch without them shows the company's.
export const createBranch = (payload) => client.post('branches', payload).then((r) => r.data.data)

export const updateBranch = (id, payload) => client.put(`branches/${id}`, payload).then((r) => r.data.data)
