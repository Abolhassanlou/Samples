// The qualification list the event form shows: every skill, with its sub-branches right under it
// ("Mathematic" → "Algebra", "Geometry"). The server names a branch "Mathematic: Algebra"; here a branch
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

  const rows = []
  for (const p of parents) {
    rows.push({ id: p.id, label: p.name, branch: false })
    for (const b of branches.get(p.id) || []) rows.push({ id: b.id, label: b.option_value || b.name, branch: true })
    branches.delete(p.id)
  }
  // A branch whose skill is not in the list (should not happen) is still offered, under its full name.
  for (const orphans of branches.values()) for (const b of orphans) rows.push({ id: b.id, label: b.name, branch: false })

  return rows
}
