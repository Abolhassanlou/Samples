// One shared copy of the company's role list, so the event form and the Event settings
// page always agree (a role made in one place is there in the other).
import { ref } from 'vue'
import { fetchShiftRoles, createShiftRole, updateShiftRole, deleteShiftRole } from '@/api/shiftRoles'

export const shiftRoles = ref([])
export const shiftRolesLoaded = ref(false)

const byName = (a, b) => a.name.localeCompare(b.name, undefined, { sensitivity: 'base' })

export async function loadShiftRoles(force = false) {
  if (shiftRolesLoaded.value && !force) return
  try {
    shiftRoles.value = (await fetchShiftRoles()).sort(byName)
    shiftRolesLoaded.value = true
  } catch {
    /* the form still works without the list — roles just can't be picked */
  }
}

export async function addShiftRole(name, description = '') {
  const role = await createShiftRole({ name: name.trim(), description: description.trim() || null })
  shiftRoles.value = [...shiftRoles.value, role].sort(byName)
  return role
}

export async function renameShiftRole(id, patch) {
  const role = await updateShiftRole(id, patch)
  shiftRoles.value = shiftRoles.value.map((r) => (r.id === id ? { ...r, ...role } : r)).sort(byName)
  return role
}

export async function removeShiftRole(id) {
  await deleteShiftRole(id)
  shiftRoles.value = shiftRoles.value.filter((r) => r.id !== id)
}

/** Message of a failed role call — "The name has already been taken." and the like. */
export function roleError(error) {
  const errors = error.response?.data?.errors
  if (errors) return Object.values(errors).flat()[0]
  return error.response?.data?.message || 'That did not work. Please try again.'
}
