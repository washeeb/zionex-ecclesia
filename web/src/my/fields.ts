// The details a member may ask to change (the server's MemberProfile::FIELDS), as people read them.

export const FIELDS: { key: string; label: string; kind?: 'date' | 'email' | 'tel' | 'choice'; choices?: Record<string, string> }[] = [
  { key: 'first_name', label: 'First name' },
  { key: 'last_name', label: 'Last name' },
  { key: 'other_names', label: 'Other names' },
  { key: 'gender', label: 'Gender', kind: 'choice', choices: { female: 'Female', male: 'Male' } },
  { key: 'date_of_birth', label: 'Date of birth', kind: 'date' },
  { key: 'phone', label: 'Phone', kind: 'tel' },
  { key: 'email', label: 'E-mail', kind: 'email' },
  { key: 'address', label: 'Address' },
  { key: 'occupation', label: 'Occupation' },
  { key: 'marital_status', label: 'Marital status', kind: 'choice',
    choices: { single: 'Single', married: 'Married', widowed: 'Widowed', divorced: 'Divorced', separated: 'Separated' } },
  { key: 'allergies', label: 'Allergies' },
]

export const ROLES: Record<string, string> = { head: 'Head', spouse: 'Spouse', child: 'Child', relative: 'Relative', other: 'Other' }

/** A detail as people read it: the choice's words, a date written out, a dash for nothing. */
export function shown(key: string, value: string | null | undefined): string {
  if (value === null || value === undefined || value === '') return '—'
  const f = FIELDS.find((x) => x.key === key)
  if (f?.choices) return f.choices[value] ?? value
  if (f?.kind === 'date') return new Date(`${value}T00:00:00`).toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' })
  return value
}

export const labelOf = (key: string) => FIELDS.find((f) => f.key === key)?.label ?? key
