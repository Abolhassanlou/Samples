import client from '@/api/client'

// The company's own roles for events ("Waiter", "Bartender", "Driver" …).
// [{ id, name, description, shifts_count }]
export const fetchShiftRoles = () => client.get('shift-roles').then((r) => r.data.data)

export const createShiftRole = (payload) => client.post('shift-roles', payload).then((r) => r.data.data)

export const updateShiftRole = (id, payload) => client.put(`shift-roles/${id}`, payload).then((r) => r.data.data)

export const deleteShiftRole = (id) => client.delete(`shift-roles/${id}`).then((r) => r.data)
