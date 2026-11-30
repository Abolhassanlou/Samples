// What the three "qualification policy" values mean, in words a first-time
// user understands. One place, so every dropdown and tooltip says the same.

export const POLICIES = [
  {
    value: 'strict',
    label: 'Strict',
    long: 'Strict — only qualified workers',
    help: 'Only workers who have every required skill can see this shift. You can’t assign anyone who is missing one.',
  },
  {
    value: 'warn',
    label: 'Warn',
    long: 'Warn — everyone, mismatches flagged',
    help: 'Everyone can see it and apply. Workers who miss a required skill get a warning on your lists, so you decide.',
  },
  {
    value: 'override',
    label: 'Override',
    long: 'Override — everyone, no warning',
    help: 'Everyone can see it and apply, with no warning. Use it when you are short of people.',
  },
]

export const POLICY_NOTE = 'This only matters if the shift lists required skills.'

export const policyLabel = (value) => POLICIES.find((p) => p.value === value)?.label || value
