// The skills the event form shows, one group each: the skill and its sub-branches ("Mathematic" → "Algebra",
// "Geometry"). The server names a branch "Mathematic: Algebra"; here a branch
// is listed by its option only, indented under its skill.
export function groupQualifications(list) {
  const branches = new Map()
  const parents = []
  for (const q of list || []) {
    if (q.parent_qualification_id) {
      if (!branches.has(q.parent_qualification_id)) branches.set(q.parent_qualification_id, [])
      branches.get(q.parent_qualification_id).push(q)
    } else {
      parents.push(q)
    }
  }

  const groups = parents.map((p) => {
    const own = (branches.get(p.id) || []).map((b) => ({ id: b.id, label: b.option_value || b.name }))
    branches.delete(p.id)
    return { id: p.id, label: p.name, branches: own }
  })
  // A branch whose skill is not in the list (should not happen) is still offered, under its full name.
  for (const orphans of branches.values()) for (const b of orphans) groups.push({ id: b.id, label: b.name, branches: [] })

  return groups
}
