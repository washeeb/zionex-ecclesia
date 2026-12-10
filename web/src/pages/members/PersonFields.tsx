import { Field, Input, Select, Textarea } from '@fluentui/react-components'
import type { MemberChoices } from '../../types'

/** A person's own details, as typed: the same fields when adding someone and when changing their record. */
export type Details = {
  first_name: string; last_name: string; other_names: string; gender: string; date_of_birth: string; phone: string; email: string
  address: string; occupation: string; marital_status: string; first_visit_on: string; invited_by: string; allergies: string; care_notes: string
}

export const emptyDetails: Details = {
  first_name: '', last_name: '', other_names: '', gender: '', date_of_birth: '', phone: '', email: '', address: '', occupation: '',
  marital_status: '', first_visit_on: '', invited_by: '', allergies: '', care_notes: '',
}

/** Empty boxes go to the server as "nothing", so a cleared field is cleared. */
export const detailsBody = (d: Details) => Object.fromEntries(Object.entries(d).map(([k, v]) => [k, v.trim() === '' ? null : v.trim()]))

export function PersonFields({ value, onChange, choices, visitor }: {
  value: Details; onChange: (d: Details) => void; choices: MemberChoices; visitor?: boolean
}) {
  const set = (k: keyof Details) => (_: unknown, d: { value: string }) => onChange({ ...value, [k]: d.value })
  const today = new Date().toISOString().slice(0, 10)
  return (
    <>
      <Field label="First name" required><Input value={value.first_name} onChange={set('first_name')} autoFocus /></Field>
      <Field label="Last name" required><Input value={value.last_name} onChange={set('last_name')} /></Field>
      <Field label="Phone"><Input type="tel" value={value.phone} onChange={set('phone')} /></Field>
      {visitor && (
        <>
          <Field label="First visit"><Input type="date" max={today} value={value.first_visit_on} onChange={set('first_visit_on')} /></Field>
          <Field label="Invited by" hint="Who brought them, if anyone."><Input value={value.invited_by} onChange={set('invited_by')} /></Field>
        </>
      )}
      <Field label="Other names"><Input value={value.other_names} onChange={set('other_names')} /></Field>
      <Field label="Gender">
        <Select value={value.gender} onChange={set('gender')}>
          <option value="">Not given</option>
          {Object.entries(choices.genders).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
        </Select>
      </Field>
      <Field label="Date of birth"><Input type="date" max={today} value={value.date_of_birth} onChange={set('date_of_birth')} /></Field>
      <Field label="E-mail address"><Input type="email" value={value.email} onChange={set('email')} /></Field>
      <Field label="Address"><Textarea value={value.address} onChange={set('address')} /></Field>
      <Field label="Occupation"><Input value={value.occupation} onChange={set('occupation')} /></Field>
      <Field label="Marital status">
        <Select value={value.marital_status} onChange={set('marital_status')}>
          <option value="">Not given</option>
          {Object.entries(choices.marital).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
        </Select>
      </Field>
      {!visitor && (
        <>
          <Field label="First visit"><Input type="date" max={today} value={value.first_visit_on} onChange={set('first_visit_on')} /></Field>
          <Field label="Invited by"><Input value={value.invited_by} onChange={set('invited_by')} /></Field>
        </>
      )}
      <Field label="Allergies" hint="Printed on a child's label at children's check-in.">
        <Input value={value.allergies} onChange={set('allergies')} maxLength={255} />
      </Field>
      <Field label="Care notes" hint="For the children's room: needs, medicine, who to call. Seen by those who check children in.">
        <Textarea value={value.care_notes} onChange={set('care_notes')} maxLength={1000} />
      </Field>
    </>
  )
}
