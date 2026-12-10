import { Checkbox, Field, Input, MessageBar, MessageBarBody, Radio, RadioGroup, Select } from '@fluentui/react-components'
import { useEffect, useState } from 'react'
import { get, post } from '../../api'
import { FormDialog, useUi } from '../../components/ui'
import { go } from '../../router'
import type { MemberChoices, MemberFull, MemberRow } from '../../types'
import { PersonFields, detailsBody, emptyDetails, type Details } from './PersonFields'

type Household = { id: string; name: string; members: number }

/**
 * Add a member, or a first-timer (a visitor at the first stage, who can be given a follow-up in the same step).
 * Before adding, it looks for someone already recorded with the same name or phone: pressing Add again adds anyway.
 */
export function AddMember({ kind, choices, onClose, onAdded, unitId }: {
  kind: 'member' | 'visitor'; choices: MemberChoices; onClose: () => void
  /** Instead of opening the new record (check-in adds a first-timer and checks them in). */
  onAdded?: (m: MemberFull) => Promise<void> | void; unitId?: string
}) {
  const ui = useUi()
  const visitor = kind === 'visitor'
  const assemblies = choices.assemblies.filter((a) => a.can_add)
  const stageFor = (key: string) => choices.stages.find((s) => s.key === key && s.is_active)?.id ?? choices.stages.find((s) => s.is_active)?.id ?? ''
  const [d, setD] = useState<Details>({ ...emptyDetails, first_visit_on: visitor ? new Date().toISOString().slice(0, 10) : '' })
  const [unit, setUnit] = useState(unitId && assemblies.some((a) => a.id === unitId) ? unitId : assemblies.length === 1 ? assemblies[0].id : '')
  const [stage, setStage] = useState(stageFor(visitor ? 'first_timer' : 'member'))
  const [home, setHome] = useState<'none' | 'join' | 'new'>('none')
  const [households, setHouseholds] = useState<Household[]>([])
  const [householdId, setHouseholdId] = useState('')
  const [householdName, setHouseholdName] = useState('')
  const [role, setRole] = useState('')
  const [follow, setFollow] = useState(visitor)
  const [followKind, setFollowKind] = useState('call')
  const [assignees, setAssignees] = useState<{ id: string; name: string }[]>([])
  const [assignee, setAssignee] = useState('')
  const [similar, setSimilar] = useState<MemberRow[] | null>(null)

  useEffect(() => {
    if (!unit) return
    void get<Household[]>(`/api/households?unit_id=${unit}`).then(setHouseholds).catch(() => setHouseholds([]))
    void get<{ id: string; name: string }[]>(`/api/follow-ups/assignees?unit_id=${unit}`).then(setAssignees).catch(() => setAssignees([]))
  }, [unit])
  // A changed name or phone needs a fresh look for duplicates.
  useEffect(() => setSimilar(null), [d.first_name, d.last_name, d.phone])

  const submit = async () => {
    if (similar === null) {
      const q = new URLSearchParams({ first_name: d.first_name.trim() || '-', last_name: d.last_name.trim() || '-', phone: d.phone })
      const found = d.first_name.trim() && d.last_name.trim() ? await get<MemberRow[]>(`/api/members/similar?${q}`) : []
      setSimilar(found)
      if (found.length) throw new Error('Someone like this is already recorded (below). Open them instead, or press Add again to add a new record.')
    }
    const household = home === 'join' ? { id: householdId, role: role || null } : home === 'new' ? { name: householdName || `${d.last_name.trim()} family`, role: role || null } : null
    const made = await post<MemberFull>('/api/members', {
      ...detailsBody(d), unit_id: unit, stage_id: stage, household,
      follow_up: follow ? { kind: followKind, assigned_to: assignee || null } : null,
    })
    if (onAdded) await onAdded(made)
    else go(`/members/${made.id}`)
  }

  return (
    <FormDialog open title={visitor ? 'Add a first-timer' : 'Add a member'} submit="Add" onClose={onClose} onSubmit={submit}>
      {assemblies.length === 0 && <MessageBar intent="warning"><MessageBarBody>You may not add people at any open assembly.</MessageBarBody></MessageBar>}
      {similar && similar.length > 0 && (
        <div>
          {similar.map((m) => (
            <div key={m.id}><a href={`/app/members/${m.id}`} onClick={(e) => { e.preventDefault(); onClose(); go(`/members/${m.id}`) }}>
              {m.name}</a> <span className={ui.muted}>{m.reference} · {m.stage.name} · {m.unit.name}{m.phone ? ` · ${m.phone}` : ''}</span></div>
          ))}
        </div>
      )}
      <Field label="Assembly" required>
        <Select value={unit} onChange={(_, x) => { setUnit(x.value); setHome('none'); setAssignee('') }}>
          <option value="">Choose…</option>
          {assemblies.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
        </Select>
      </Field>
      <PersonFields value={d} onChange={setD} choices={choices} visitor={visitor} />
      <Field label="Stage of the journey" required>
        <Select value={stage} onChange={(_, x) => setStage(x.value)}>
          {choices.stages.filter((s) => s.is_active).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
        </Select>
      </Field>
      <Field label="Household">
        <RadioGroup layout="horizontal" value={home} onChange={(_, x) => setHome(x.value as typeof home)}>
          <Radio value="none" label="None" />
          <Radio value="join" label="Join one" disabled={!unit || households.length === 0} />
          <Radio value="new" label="Start one" />
        </RadioGroup>
      </Field>
      {home === 'join' && (
        <Field label="Which household" required>
          <Select value={householdId} onChange={(_, x) => setHouseholdId(x.value)}>
            <option value="">Choose…</option>
            {households.map((h) => <option key={h.id} value={h.id}>{h.name} ({h.members})</option>)}
          </Select>
        </Field>
      )}
      {home === 'new' && (
        <Field label="Household name"><Input value={householdName} placeholder={`${d.last_name.trim() || 'Their'} family`} onChange={(_, x) => setHouseholdName(x.value)} /></Field>
      )}
      {home !== 'none' && (
        <Field label="Their place in it">
          <Select value={role} onChange={(_, x) => setRole(x.value)}>
            <option value="">{home === 'new' ? 'Head' : 'Other'}</option>
            {Object.entries(choices.household_roles).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
          </Select>
        </Field>
      )}
      <Checkbox checked={follow} onChange={(_, x) => setFollow(!!x.checked)} label="Give someone a follow-up (a call, visit or message)" />
      {follow && (
        <div className={ui.row}>
          <Field label="What">
            <Select value={followKind} onChange={(_, x) => setFollowKind(x.value)}>
              {Object.entries(choices.follow_up_kinds).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
            </Select>
          </Field>
          <Field label="Given to" hint="Due in two days.">
            <Select value={assignee} onChange={(_, x) => setAssignee(x.value)}>
              <option value="">Nobody yet</option>
              {assignees.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
            </Select>
          </Field>
        </div>
      )}
    </FormDialog>
  )
}
