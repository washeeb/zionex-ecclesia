import {
  Badge, Button, Checkbox, Field, Input, Menu, MenuItem, MenuList, MenuPopover, MenuTrigger, MessageBar, MessageBarBody, Radio, RadioGroup, Select, Table,
  TableBody, TableCell, TableHeader, TableHeaderCell, TableRow, Textarea,
} from '@fluentui/react-components'
import { ArrowLeftRegular, MoreHorizontalRegular } from '@fluentui/react-icons'
import { Card, download, rememberPage } from '@washeeb/zionex-office-ui'
import { MemberCard, PrintSheet, type CardData } from '../../components/Print'
import { useCallback, useEffect, useRef, useState } from 'react'
import { del, get, patch, post } from '../../api'
import { ErrorBar, FormDialog, Loading, PageHeader, ReasonDialog, useUi } from '../../components/ui'
import { go } from '../../router'
import type { Collector, FollowUpBrief, MemberChoices, MemberFull } from '../../types'
import { MemberGiving } from '../giving/MemberGiving'
import { PersonFields, detailsBody, type Details } from './PersonFields'

type Dialog = 'edit' | 'stage' | 'status' | 'transfer' | 'consent' | 'follow' | 'erase' | 'household' | { done: FollowUpBrief } | { cancel: FollowUpBrief }
const day = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '')

/** One person's record: details, household, journey, consent and follow-ups, and what may be done with them. */
export function MemberDetail({ id }: { id: string }) {
  const ui = useUi()
  const [m, setM] = useState<MemberFull | null>(null)
  const [c, setC] = useState<MemberChoices | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [dialog, setDialog] = useState<Dialog | null>(null)
  const load = useCallback(() => get<MemberFull>(`/api/members/${id}`).then(setM).catch(setError), [id])
  useEffect(() => { void load(); void get<MemberChoices>('/api/members/choices').then(setC).catch(setError) }, [load])
  // The tab and Recent name the person (the frame only knows the menu's pages).
  const shown = m?.name
  useEffect(() => {
    if (!shown) return
    const church = document.title.split(' · ').pop()
    document.title = `${shown} · ${church}`
    rememberPage(`/members/${id}`, shown)
  }, [shown, id])
  if (!m || !c) return error ? <ErrorBar error={error} /> : <Loading />
  const close = () => setDialog(null)
  const save = (fn: () => Promise<MemberFull | unknown>) => async () => { const r = await fn(); if (r && typeof r === 'object' && 'reference' in r) setM(r as MemberFull); else await load() }
  const erased = m.status === 'erased'

  return (
    <div className={ui.page}>
      <div><Button appearance="subtle" icon={<ArrowLeftRegular />} onClick={() => go('/members')}>Members</Button></div>
      <PageHeader title={m.name} intro={`${m.reference} · ${m.unit.name}${m.status !== 'active' ? ` · ${c.statuses[m.status]}${m.status_on ? ` (${day(m.status_on)})` : ''}` : ''}`}
        actions={(m.can.change || m.can.erase) && (
          <div className={ui.row}>
            {m.can.change && <Button appearance="primary" onClick={() => setDialog('edit')}>Change details</Button>}
            <Menu>
              <MenuTrigger disableButtonEnhancement><Button icon={<MoreHorizontalRegular />}>More</Button></MenuTrigger>
              <MenuPopover><MenuList>
                {m.can.change && <MenuItem onClick={() => setDialog('stage')}>Move on the journey</MenuItem>}
                {m.can.change && <MenuItem onClick={() => setDialog('follow')}>Give a follow-up</MenuItem>}
                {m.can.change && <MenuItem onClick={() => setDialog('consent')}>Record consent</MenuItem>}
                {m.can.change && <MenuItem onClick={() => setDialog('status')}>Change status (moved, died, left)</MenuItem>}
                {m.can.change && <MenuItem onClick={() => setDialog('transfer')}>Transfer to another assembly</MenuItem>}
                {m.can.change && <MenuItem onClick={() => { setError(null); void download(`/api/members/${m.id}/data`, `${m.reference}-data.json`).then((p) => p && setError(p)) }}>
                  Download everything held on them</MenuItem>}
                {m.can.erase && <MenuItem onClick={() => setDialog('erase')}>Erase on their request…</MenuItem>}
              </MenuList></MenuPopover>
            </Menu>
          </div>
        )} />
      <ErrorBar error={error} />
      {erased && <MessageBar intent="info"><MessageBarBody>This person's details were erased at their request on {day(m.erased_at)}. Only the number and dates remain.</MessageBarBody></MessageBar>}

      <Card title="Details">
        <dl className={ui.facts}>
          {([['Stage', <Badge key="s" appearance="tint" color="brand">{m.stage.name}</Badge>], ['Phone', m.phone], ['E-mail', m.email],
            ['Gender', m.gender ? c.genders[m.gender] : null], ['Date of birth', day(m.date_of_birth)], ['Marital status', m.marital_status ? c.marital[m.marital_status] : null],
            ['Occupation', m.occupation], ['Address', m.address], ['First visit', day(m.first_visit_on)], ['Invited by', m.invited_by], ['Other names', m.other_names],
            ['Allergies', m.allergies], ['Care notes', m.care_notes],
          ] as const).filter(([, v]) => v).map(([k, v]) => <div key={k}><dt className={ui.muted}>{k}</dt><dd>{v}</dd></div>)}
        </dl>
      </Card>

      <PhotoAndCard m={m} onChanged={setM} />
      {m.is_child && !erased && <Collectors m={m} onChanged={load} />}
      {m.attendance.length > 0 && (
        <Card title="Recent attendance">
          {m.attendance.map((a) => (
            <div key={a.service_id}><a href={`/app/services/${a.service_id}`} onClick={(e) => { e.preventDefault(); go(`/services/${a.service_id}`) }}>{a.name}</a>
              <span className={ui.muted}> · {day(a.held_on)}</span></div>
          ))}
        </Card>
      )}

      {(m.groups.length > 0 || m.ministries.length > 0) && (
        <Card title="Groups and ministries">
          {m.ministries.map((x) => <div key={`d${x.id}`}><strong>{x.name}</strong> <span className={ui.muted}>· {x.role} · since {day(x.since)}</span></div>)}
          {m.groups.map((x) => (
            <div key={`g${x.id}`}><a href={`/app/groups/${x.id}`} onClick={(e) => { e.preventDefault(); go(`/groups/${x.id}`) }}>{x.name}</a>
              <span className={ui.muted}> · {x.role} · since {day(x.since)}</span></div>
          ))}
        </Card>
      )}

      {m.can.giving && <MemberGiving member={{ id: m.id, name: m.name }} record={!!m.can.record_giving} />}
      {(m.care !== null || m.can.care) && !erased && (
        <Card title="Pastoral care" actions={<div className={ui.row}>
          {m.can.care && <Button size="small" onClick={() => go(`/care?new=1&member_id=${m.id}`)}>Raise a care case</Button>}
          {(m.can.care || m.can.change) && <Button size="small" onClick={() => go(`/prayer?new=1&member_id=${m.id}`)}>Prayer request</Button>}</div>}>
          {(m.care ?? []).length === 0 ? <p className={ui.muted}>No care cases you may see.</p> : (m.care ?? []).map((x) => (
            <div key={x.id}><a href={`/app/care/${x.id}`} onClick={(e) => { e.preventDefault(); go(`/care/${x.id}`) }}>{x.reference}</a>
              <span className={ui.muted}> · {x.kind_label} · {x.status === 'open' ? 'open' : 'closed'} · {day(x.opened_on)}</span></div>
          ))}
        </Card>
      )}

      <Card title="Household" actions={m.can.change && m.household_detail && <Button size="small" onClick={() => setDialog('household')}>Change household</Button>}>
        {m.household_detail ? (
          <>
            <p><strong>{m.household_detail.name}</strong>{m.household?.role && ` · ${c.household_roles[m.household.role]}`}
              {m.household_detail.address && <span className={ui.muted}> · {m.household_detail.address}</span>}
              {m.household_detail.phone && <span className={ui.muted}> · {m.household_detail.phone}</span>}</p>
            {m.housemates.map((h) => (
              <div key={h.id}><a href={`/app/members/${h.id}`} onClick={(e) => { e.preventDefault(); go(`/members/${h.id}`) }}>{h.name}</a>
                <span className={ui.muted}> · {h.household?.role ? c.household_roles[h.household.role] : ''} · {h.stage.name}</span></div>
            ))}
          </>
        ) : <p className={ui.muted}>Not in a household. Change details to put them in one.</p>}
      </Card>

      <Card title="Journey">
        {m.milestones.map((x, i) => <div key={i}><strong>{x.stage}</strong> <span className={ui.muted}>· {day(x.on)}{x.by ? ` · recorded by ${x.by}` : ''}</span></div>)}
      </Card>

      <Card title="Consent">
        <Table size="small">
          <TableHeader><TableRow><TableHeaderCell>For</TableHeaderCell><TableHeaderCell>Now</TableHeaderCell><TableHeaderCell>How, when</TableHeaderCell></TableRow></TableHeader>
          <TableBody>
            {m.consents.map((x) => (
              <TableRow key={x.purpose}>
                <TableCell>{x.label}</TableCell>
                <TableCell>{x.granted === null ? <span className={ui.muted}>Not asked</span> : x.granted ? <Badge color="success">Given</Badge> : <Badge color="danger">Withdrawn</Badge>}</TableCell>
                <TableCell className={ui.muted}>{x.how ? `${c.consent_how[x.how]}, ${day(x.on)}` : ''}</TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </Card>

      <Card title="Follow-ups" actions={m.can.change && <Button size="small" onClick={() => setDialog('follow')}>Give a follow-up</Button>}>
        {m.follow_ups.length === 0 && <p className={ui.muted}>None yet.</p>}
        {m.follow_ups.map((f) => (
          <div key={f.id} className={ui.row} style={{ justifyContent: 'space-between' }}>
            <div>
              <strong>{c.follow_up_kinds[f.kind]}</strong> by {day(f.due_on)} · {f.assignee?.name ?? 'nobody yet'}{' '}
              <Badge appearance="outline" color={f.status === 'open' ? 'warning' : f.status === 'done' ? 'success' : 'subtle'}>{f.status}</Badge>
              {f.outcome && <div className={ui.muted}>{f.outcome}{f.done_by ? ` (${f.done_by})` : ''}</div>}
            </div>
            {f.can_close && (
              <div className={ui.row}>
                <Button size="small" onClick={() => setDialog({ done: f })}>Done</Button>
                <Button size="small" appearance="subtle" onClick={() => setDialog({ cancel: f })}>Cancel</Button>
              </div>
            )}
          </div>
        ))}
      </Card>

      {dialog === 'edit' && <EditDetails m={m} c={c} onClose={close} onSaved={setM} />}
      {dialog === 'household' && m.household_detail && <EditHousehold h={m.household_detail} onClose={close} onSaved={load} />}
      {dialog === 'stage' && <StageDialog m={m} c={c} onClose={close} onSubmit={(b) => save(() => post(`/api/members/${m.id}/stage`, b))()} />}
      {dialog === 'status' && <StatusDialog m={m} c={c} onClose={close} onSubmit={(b) => save(() => post(`/api/members/${m.id}/status`, b))()} />}
      {dialog === 'transfer' && <TransferDialog m={m} c={c} onClose={close} onSubmit={(b) => save(() => post(`/api/members/${m.id}/transfer`, b))()} />}
      {dialog === 'consent' && <ConsentDialog c={c} onClose={close} onSubmit={(b) => save(() => post(`/api/members/${m.id}/consents`, b))()} />}
      {dialog === 'follow' && <FollowDialog m={m} c={c} onClose={close} onSubmit={(b) => save(() => post(`/api/members/${m.id}/follow-ups`, b))()} />}
      {dialog === 'erase' && <EraseDialog m={m} onClose={close} onSubmit={(b) => save(() => post(`/api/members/${m.id}/erase`, b))()} />}
      {dialog && typeof dialog === 'object' && 'done' in dialog && (
        <OutcomeDialog onClose={close} onSubmit={(outcome) => save(() => post(`/api/follow-ups/${dialog.done.id}/done`, { outcome }))()} />
      )}
      {dialog && typeof dialog === 'object' && 'cancel' in dialog && (
        <ReasonDialog open title="Cancel this follow-up" what="It leaves the to-do list of the person it was given to." submit="Cancel it" onClose={close}
          onSubmit={(reason) => save(() => post(`/api/follow-ups/${dialog.cancel.id}/cancel`, { reason }))()} />
      )}
    </div>
  )
}

function EditDetails({ m, c, onClose, onSaved }: { m: MemberFull; c: MemberChoices; onClose: () => void; onSaved: (m: MemberFull) => void }) {
  const pick = (v: string | null) => v ?? ''
  const [d, setD] = useState<Details>({
    first_name: m.first_name, last_name: m.last_name, other_names: pick(m.other_names), gender: pick(m.gender), date_of_birth: pick(m.date_of_birth),
    phone: pick(m.phone), email: pick(m.email), address: pick(m.address), occupation: pick(m.occupation), marital_status: pick(m.marital_status),
    first_visit_on: pick(m.first_visit_on), invited_by: pick(m.invited_by), allergies: pick(m.allergies), care_notes: pick(m.care_notes),
  })
  const [home, setHome] = useState<'keep' | 'join' | 'new' | 'leave'>('keep')
  const [households, setHouseholds] = useState<{ id: string; name: string; members: number }[]>([])
  const [householdId, setHouseholdId] = useState('')
  const [householdName, setHouseholdName] = useState('')
  const [role, setRole] = useState(m.household?.role ?? '')
  useEffect(() => { void get<typeof households>(`/api/households?unit_id=${m.unit.id}`).then(setHouseholds).catch(() => setHouseholds([])) }, [m.unit.id])
  const household = home === 'keep' ? (m.household && role !== (m.household.role ?? '') ? { id: m.household.id, role: role || null } : undefined)
    : home === 'join' ? { id: householdId, role: role || null } : home === 'new' ? { name: householdName || `${d.last_name.trim()} family`, role: role || null } : { id: null }
  return (
    <FormDialog open title={`Change ${m.name}'s details`} submit="Save" onClose={onClose}
      onSubmit={async () => onSaved(await patch<MemberFull>(`/api/members/${m.id}`, { ...detailsBody(d), first_name: d.first_name, last_name: d.last_name, household }))}>
      <PersonFields value={d} onChange={setD} choices={c} />
      <Field label="Household">
        <RadioGroup layout="horizontal" value={home} onChange={(_, x) => setHome(x.value as typeof home)}>
          <Radio value="keep" label={m.household ? `Keep (${m.household.name})` : 'None'} />
          <Radio value="join" label="Join one" disabled={households.length === 0} />
          <Radio value="new" label="Start one" />
          {m.household && <Radio value="leave" label="Leave it" />}
        </RadioGroup>
      </Field>
      {home === 'join' && (
        <Field label="Which household" required>
          <Select value={householdId} onChange={(_, x) => setHouseholdId(x.value)}>
            <option value="">Choose…</option>
            {households.filter((h) => h.id !== m.household?.id).map((h) => <option key={h.id} value={h.id}>{h.name} ({h.members})</option>)}
          </Select>
        </Field>
      )}
      {home === 'new' && <Field label="Household name"><Input value={householdName} placeholder={`${d.last_name} family`} onChange={(_, x) => setHouseholdName(x.value)} /></Field>}
      {home !== 'leave' && (home !== 'keep' || m.household) && (
        <Field label="Their place in it">
          <Select value={role} onChange={(_, x) => setRole(x.value)}>
            <option value="">Choose…</option>
            {Object.entries(c.household_roles).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
          </Select>
        </Field>
      )}
    </FormDialog>
  )
}

function EditHousehold({ h, onClose, onSaved }: { h: NonNullable<MemberFull['household_detail']>; onClose: () => void; onSaved: () => void }) {
  const [v, setV] = useState({ name: h.name, address: h.address ?? '', phone: h.phone ?? '' })
  return (
    <FormDialog open title="Change the household" submit="Save" onClose={onClose}
      onSubmit={async () => { await patch(`/api/households/${h.id}`, { name: v.name, address: v.address || null, phone: v.phone || null }); onSaved() }}>
      <Field label="Name" required><Input value={v.name} onChange={(_, x) => setV({ ...v, name: x.value })} /></Field>
      <Field label="Address"><Textarea value={v.address} onChange={(_, x) => setV({ ...v, address: x.value })} /></Field>
      <Field label="Phone"><Input type="tel" value={v.phone} onChange={(_, x) => setV({ ...v, phone: x.value })} /></Field>
    </FormDialog>
  )
}

const today = () => new Date().toISOString().slice(0, 10)

function StageDialog({ m, c, onClose, onSubmit }: { m: MemberFull; c: MemberChoices; onClose: () => void; onSubmit: (b: object) => Promise<void> }) {
  const [stage, setStage] = useState(m.stage.id)
  const [on, setOn] = useState(today())
  return (
    <FormDialog open title="Move on the journey" submit="Save" onClose={onClose} onSubmit={() => onSubmit({ stage_id: stage, on })}>
      <Field label="Stage" required>
        <Select value={stage} onChange={(_, x) => setStage(x.value)}>
          {c.stages.filter((s) => s.is_active || s.id === m.stage.id).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
        </Select>
      </Field>
      <Field label="Reached on" hint="Baptised last Easter? Give that day."><Input type="date" max={today()} value={on} onChange={(_, x) => setOn(x.value)} /></Field>
    </FormDialog>
  )
}

function StatusDialog({ m, c, onClose, onSubmit }: { m: MemberFull; c: MemberChoices; onClose: () => void; onSubmit: (b: object) => Promise<void> }) {
  const [status, setStatus] = useState(m.status === 'active' ? 'moved_away' : 'active')
  const [on, setOn] = useState(today())
  const [reason, setReason] = useState('')
  return (
    <FormDialog open title="Change status" submit="Save" onClose={onClose} onSubmit={() => onSubmit({ status, on, reason })}>
      <Field label="Status" required>
        <Select value={status} onChange={(_, x) => setStatus(x.value)}>
          {Object.entries(c.statuses).filter(([k]) => k !== 'erased').map(([k, v]) => <option key={k} value={k}>{v}</option>)}
        </Select>
      </Field>
      {status !== 'active' && <Field label="Since"><Input type="date" max={today()} value={on} onChange={(_, x) => setOn(x.value)} /></Field>}
      <Field label="Reason (kept in the audit trail)" required><Textarea value={reason} onChange={(_, x) => setReason(x.value)} /></Field>
    </FormDialog>
  )
}

function TransferDialog({ m, c, onClose, onSubmit }: { m: MemberFull; c: MemberChoices; onClose: () => void; onSubmit: (b: object) => Promise<void> }) {
  const [unit, setUnit] = useState('')
  const [reason, setReason] = useState('')
  return (
    <FormDialog open title={`Transfer ${m.name}`} submit="Transfer" onClose={onClose} onSubmit={() => onSubmit({ unit_id: unit, reason })}>
      <p>They leave their household, which stays at {m.unit.name}.</p>
      <Field label="To" required>
        <Select value={unit} onChange={(_, x) => setUnit(x.value)}>
          <option value="">Choose…</option>
          {c.assemblies.filter((a) => a.can_add && a.id !== m.unit.id).map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
        </Select>
      </Field>
      <Field label="Reason (kept in the audit trail)" required><Textarea value={reason} onChange={(_, x) => setReason(x.value)} /></Field>
    </FormDialog>
  )
}

function ConsentDialog({ c, onClose, onSubmit }: { c: MemberChoices; onClose: () => void; onSubmit: (b: object) => Promise<void> }) {
  const [v, setV] = useState({ purpose: c.consents[0]?.key ?? '', granted: 'yes', how: 'form', note: '' })
  const what = c.consents.find((x) => x.key === v.purpose)?.what
  return (
    <FormDialog open title="Record consent" submit="Record" onClose={onClose}
      onSubmit={() => onSubmit({ purpose: v.purpose, granted: v.granted === 'yes', how: v.how, note: v.note || null })}>
      <Field label="For" required hint={what}>
        <Select value={v.purpose} onChange={(_, x) => setV({ ...v, purpose: x.value })}>
          {c.consents.map((x) => <option key={x.key} value={x.key}>{x.label}</option>)}
        </Select>
      </Field>
      <RadioGroup layout="horizontal" value={v.granted} onChange={(_, x) => setV({ ...v, granted: x.value })}>
        <Radio value="yes" label="Given" /><Radio value="no" label="Withdrawn or refused" />
      </RadioGroup>
      <Field label="How" required>
        <Select value={v.how} onChange={(_, x) => setV({ ...v, how: x.value })}>
          {Object.entries(c.consent_how).map(([k, x]) => <option key={k} value={k}>{x}</option>)}
        </Select>
      </Field>
      <Field label="Note"><Input value={v.note} onChange={(_, x) => setV({ ...v, note: x.value })} /></Field>
    </FormDialog>
  )
}

function FollowDialog({ m, c, onClose, onSubmit }: { m: MemberFull; c: MemberChoices; onClose: () => void; onSubmit: (b: object) => Promise<void> }) {
  const [v, setV] = useState({ kind: 'call', due_on: '', assigned_to: '' })
  const [people, setPeople] = useState<{ id: string; name: string }[]>([])
  useEffect(() => { void get<typeof people>(`/api/members/${m.id}/assignees`).then(setPeople).catch(() => setPeople([])) }, [m.id])
  return (
    <FormDialog open title={`Follow up ${m.first_name}`} submit="Give it" onClose={onClose}
      onSubmit={() => onSubmit({ kind: v.kind, due_on: v.due_on || null, assigned_to: v.assigned_to || null })}>
      <Field label="What">
        <Select value={v.kind} onChange={(_, x) => setV({ ...v, kind: x.value })}>
          {Object.entries(c.follow_up_kinds).map(([k, x]) => <option key={k} value={k}>{x}</option>)}
        </Select>
      </Field>
      <Field label="By" hint="Empty: in two days."><Input type="date" min={today()} value={v.due_on} onChange={(_, x) => setV({ ...v, due_on: x.value })} /></Field>
      <Field label="Given to" hint="Staff who may see members at their assembly. They hear through the bell.">
        <Select value={v.assigned_to} onChange={(_, x) => setV({ ...v, assigned_to: x.value })}>
          <option value="">Nobody yet</option>
          {people.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
        </Select>
      </Field>
    </FormDialog>
  )
}

export function OutcomeDialog({ onClose, onSubmit }: { onClose: () => void; onSubmit: (outcome: string) => Promise<void> }) {
  const [outcome, setOutcome] = useState('')
  return (
    <FormDialog open title="Follow-up done" submit="Done" onClose={onClose} onSubmit={() => onSubmit(outcome)}>
      <Field label="What came of it" required hint="Kept with the follow-up, not in the audit trail.">
        <Textarea value={outcome} onChange={(_, x) => setOutcome(x.value)} />
      </Field>
    </FormDialog>
  )
}

function EraseDialog({ m, onClose, onSubmit }: { m: MemberFull; onClose: () => void; onSubmit: (b: object) => Promise<void> }) {
  const [reason, setReason] = useState('')
  const [confirm, setConfirm] = useState('')
  return (
    <FormDialog open danger title={`Erase ${m.name}'s details`} submit="Erase for good" onClose={onClose} onSubmit={() => onSubmit({ reason, confirm })}>
      <MessageBar intent="warning"><MessageBarBody>
        Only when the person asks (Data Protection Act, 2012). Their name, contact details, household and notes are erased and cannot be brought back.
        Their number, journey dates and consent dates stay, so the church's counts still add up. Download everything held on them first if they asked for a copy.
      </MessageBarBody></MessageBar>
      <Field label="Reason (kept in the audit trail; do not write their name)" required><Textarea value={reason} onChange={(_, x) => setReason(x.value)} /></Field>
      <Field label={`Type ${m.reference} to confirm`} required><Input value={confirm} onChange={(_, x) => setConfirm(x.value)} /></Field>
    </FormDialog>
  )
}

/** Their photo (only with consent for photos) and the member card scanned at check-in. */
function PhotoAndCard({ m, onChanged }: { m: MemberFull; onChanged: (m: MemberFull) => void }) {
  const ui = useUi()
  const [error, setError] = useState<unknown>(null)
  const [card, setCard] = useState<CardData | null>(null)
  const [stamp, setStamp] = useState(0) // a new photo under the same address shows at once
  const picker = useRef<HTMLInputElement>(null)
  const photoConsent = m.consents.find((x) => x.purpose === 'photos')?.granted === true
  if (!m.can.change && !m.can.card && !m.photo) return null
  const upload = async (file: File | undefined) => {
    if (!file) return
    setError(null)
    const body = new FormData()
    body.append('photo', file)
    try { onChanged(await post<MemberFull>(`/api/members/${m.id}/photo`, body)); setStamp(Date.now()) } catch (e) { setError(e) }
  }
  const print = async (replace: boolean) => {
    setError(null)
    try { setCard(await get<CardData>(`/api/members/${m.id}/card${replace ? '?replace=1' : ''}`)) } catch (e) { setError(e) }
  }
  return (
    <Card title="Photo and member card">
      <ErrorBar error={error} />
      <div className={ui.row} style={{ alignItems: 'flex-start', gap: 24 }}>
        {m.photo ? <img src={`${m.photo}?v=${stamp}`} alt={`Photo of ${m.name}`} style={{ width: 120, height: 140, objectFit: 'cover', borderRadius: 8 }} />
          : <div className={ui.muted} style={{ width: 120 }}>{photoConsent ? 'No photo yet.' : 'No photo. Record consent for photos first.'}</div>}
        <div className={ui.form}>
          {m.can.change && photoConsent && (
            <div className={ui.row}>
              <input ref={picker} type="file" accept="image/png,image/jpeg,image/webp" hidden aria-label="Choose a photo"
                onChange={(e) => { void upload(e.target.files?.[0]); e.target.value = '' }} />
              <Button onClick={() => picker.current?.click()}>{m.photo ? 'Change photo' : 'Add photo'}</Button>
              {m.photo && <Button appearance="subtle" onClick={() => void del<MemberFull>(`/api/members/${m.id}/photo`).then(onChanged).catch(setError)}>Remove photo</Button>}
            </div>
          )}
          {m.can.card && (
            <div className={ui.row}>
              <Button onClick={() => void print(false)}>Print member card</Button>
              {m.has_card && <Button appearance="subtle" onClick={() => { if (window.confirm('The old card will stop working at check-in. Make a new one?')) void print(true) }}>
                Replace a lost card</Button>}
            </div>
          )}
          <span className={ui.muted}>The card's QR code is scanned at the check-in desk.</span>
        </div>
      </div>
      {card && <PrintSheet onDone={() => setCard(null)}><MemberCard card={card} /></PrintSheet>}
    </Card>
  )
}

/** Who may collect the child from the children's room: their photos are shown at pick-up. */
function Collectors({ m, onChanged }: { m: MemberFull; onChanged: () => Promise<unknown> }) {
  const ui = useUi()
  const [adding, setAdding] = useState(false)
  const [removing, setRemoving] = useState<Collector | null>(null)
  return (
    <Card title={`Who may collect ${m.first_name}`} actions={m.can.collectors && <Button size="small" onClick={() => setAdding(true)}>Add someone</Button>}>
      {m.collectors.length === 0 && <p className={ui.muted}>Nobody listed yet. Whoever brings the child may collect them with the code.</p>}
      <div className={ui.row} style={{ alignItems: 'flex-start', gap: 16 }}>
        {m.collectors.map((c) => (
          <div key={c.id} style={{ width: 140 }}>
            {c.photo ? <img src={c.photo} alt={`Photo of ${c.name}`} style={{ width: 96, height: 112, objectFit: 'cover', borderRadius: 8 }} /> : <div className={ui.muted}>No photo</div>}
            <div><strong>{c.name}</strong></div>
            <div className={ui.muted}>{c.relationship}{c.phone ? ` · ${c.phone}` : ''}</div>
            {m.can.collectors && <Button size="small" appearance="subtle" onClick={() => setRemoving(c)}>Take off</Button>}
          </div>
        ))}
      </div>
      {adding && <AddCollector m={m} onClose={() => setAdding(false)} onSaved={onChanged} />}
      {removing && <ReasonDialog open title={`Take ${removing.name} off the list`} what="Their photo is deleted." submit="Take off" onClose={() => setRemoving(null)}
        onSubmit={async (reason) => { await post(`/api/child-collectors/${removing.id}/remove`, { reason }); await onChanged() }} />}
    </Card>
  )
}

function AddCollector({ m, onClose, onSaved }: { m: MemberFull; onClose: () => void; onSaved: () => Promise<unknown> }) {
  const adults = m.housemates.filter((h) => h.household?.role !== 'child' && !m.collectors.some((c) => c.member_id === h.id))
  const [who, setWho] = useState(adults[0]?.id ?? 'other')
  const [v, setV] = useState({ name: '', phone: '', relationship: '' })
  const [photo, setPhoto] = useState<File | null>(null)
  const [agreed, setAgreed] = useState(false)
  return (
    <FormDialog open title={`Who else may collect ${m.first_name}?`} submit="Add" onClose={onClose}
      onSubmit={async () => {
        const body = new FormData()
        if (who !== 'other') body.append('member_id', who)
        else {
          body.append('name', v.name)
          if (v.phone) body.append('phone', v.phone)
          if (photo) { body.append('photo', photo); body.append('photo_agreed', agreed ? '1' : '0') }
        }
        body.append('relationship', v.relationship)
        await post(`/api/members/${m.id}/collectors`, body)
        await onSaved()
      }}>
      <RadioGroup value={who} onChange={(_, x) => setWho(x.value)}>
        {adults.map((a) => <Radio key={a.id} value={a.id} label={`${a.name} (of the household; their own photo is used)`} />)}
        <Radio value="other" label="Someone else" />
      </RadioGroup>
      {who === 'other' && (
        <>
          <Field label="Name" required><Input value={v.name} onChange={(_, x) => setV({ ...v, name: x.value })} /></Field>
          <Field label="Phone"><Input type="tel" value={v.phone} onChange={(_, x) => setV({ ...v, phone: x.value })} /></Field>
          <Field label="Photo" hint="PNG, JPEG or WebP up to 2 MB. Shown at pick-up.">
            <input type="file" accept="image/png,image/jpeg,image/webp" onChange={(e) => setPhoto(e.target.files?.[0] ?? null)} />
          </Field>
          {photo && <Checkbox checked={agreed} onChange={(_, x) => setAgreed(!!x.checked)} label="They agreed to their photo being kept for this" />}
        </>
      )}
      <Field label="How are they related to the child?" required hint="Mother, uncle, neighbour, driver…">
        <Input value={v.relationship} onChange={(_, x) => setV({ ...v, relationship: x.value })} />
      </Field>
    </FormDialog>
  )
}
