import client from '@/api/client'

/**
 * Whom to call: { company_name, branch_name, phone, phone_from, address, address_from }.
 * The phone and address of the worker's own branch; where the branch has none, the company's
 * (phone_from / address_from say which: 'branch' | 'company').
 */
export const fetchContact = () => client.get('contact').then((r) => r.data.data)
