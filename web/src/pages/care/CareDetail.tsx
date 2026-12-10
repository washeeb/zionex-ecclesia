import { Badge, Button, Checkbox, Field, Input, Select, Textarea } from '@fluentui/react-components'
import { ArrowLeftRegular } from '@fluentui/react-icons'
import { Card, rememberPage } from '@washeeb/zionex-office-ui'
import { useCallback, useEffect, useState } from 'react'
import { get, patch, post } from '../../api'
import { ErrorBar, FormDialog, Loading, PageHeader, ReasonDialog, useUi } from '../../components/ui'
import { go } from '../../router'
import type { CareFull, CareOptions } from '../../types'
import { day } from './Care'

const today = () => new Date().toLocaleDateString('en-CA')

/** One care case: what the need is, its carers, the log of visits and calls, and closing it. Opening it is recorded. */
export function CareDetail({ id }: { id: string }) {
  const ui = useUi()
  const [c, setC] = useState<CareFull | null>(null)
  const [options, setOptions] = useState<CareOptions | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [dialog, setDialog] = useState<'note' | 'edit' | 'give' | 'close' | 'reopen' | null>(null)
  const load = useCallback(() => get<CareFull>(`/api/care-cases/${id}`).then(setC).catch(setError), [id])
  useEffect(() => { void load(); void get<CareOptions>('/api/care-cases/options').then(setOptions).catch(() => undefined) }, [load])
  const ref = c?.reference
  // The tab and Recent show the case number only: a tab title shows in history and task bars, so not the person's name.
  useEffect(() => {
    if (!ref) return
    document.title = `Care case ${ref} · ${document.title.split(' · ').pop()}`
    rememberPage(`/care/${id}`, `Care case ${ref}`)
  }, [ref, id])
  if (!c) return error ? <ErrorBar error={error} /> : <Loading />
  const open = c.status === 'open'
  const act = async (fn: () => Promise<unknown>) => { setError(null); try { await fn(); await load() } catch (e) { setError(e) } }

  return (
    <div className={ui.page}>
      <div><Button appearance="subtle" icon={<ArrowLeftRegular />} onClick={() => go('/care')}>Care cases</Button></div>
      <PageHeader title={`${c.reference}: ${c.person}`} intro={`${c.kind_label} · ${c.unit} · raised ${day(c.raised_on)}${c.raised_by ? ` by ${c.raised_by}` : ''} · ${open ? 'open' : `closed ${c.closed_at ? day(c.closed_at) : ''}`}`}
        actions={c.can.work && (
          <div className={ui.row}>
            {open && <Button appearance="primary" onClick={() => setDialog('note')}>Log a visit or call</Button>}
            {open && <Button onClick={() => setDialog('edit')}>Change</Button>}
            {open ? <Button onClick={() => setDialog('close')}>Close the case</Button> : <Button onClick={() => setDialog('reopen')}>Reopen</Button>}
          </div>
        )} />
      <ErrorBar error={error} />
      <div className={ui.row}>
        {c.urgent && <Badge appearance="filled" color="danger">Urgent</Badge>}
        {c.confidential && <Badge appearance="tint" color="informative">Confidential: its carers and who raised it only</Badge>}
        {open && c.next_contact_on && <Badge appearance="tint" color={c.overdue ? 'danger' : 'brand'}>Next contact {day(c.next_contact_on)}{c.overdue ? ' (overdue)' : ''}</Badge>}
      </div>

      <Card title="The need">
        <p style={{ whiteSpace: 'pre-wrap', marginTop: 0 }}>{c.summary}</p>
        <dl className={ui.facts}>
          <div><dt className={ui.muted}>For</dt><dd>{c.member?.linked ? <a href={`/app/members/${c.member.id}`} onClick={(e) => { e.preventDefault(); go(`/members/${c.member!.id}`) }}>{c.person}</a> : c.person}
            {c.member && <span className={ui.muted}> · {c.member.reference}</span>}</dd></div>
          {(c.member?.phone || c.person_phone) && <div><dt className={ui.muted}>Phone</dt><dd>{c.member?.phone ?? c.person_phone}</dd></div>}
          {!open && c.outcome && <div><dt className={ui.muted}>How it ended</dt><dd style={{ whiteSpace: 'pre-wrap' }}>{c.outcome}</dd></div>}
        </dl>
      </Card>

      <Card title={`Carers (${c.carer_rows.length})`}>
        {c.carer_rows.length === 0 && <p className={ui.muted}>Nobody yet.</p>}
        {c.carer_rows.map((r) => (
          <div key={r.id} className={ui.row}>
            <span>{r.name} <span className={ui.muted}>· since {day(r.since)}</span></span>
            {open && (c.can.manage || r.me) && <Button size="small" appearance="subtle"
              onClick={() => void act(() => post(`/api/care-carers/${r.id}/remove`))}>{r.me ? 'Take me off' : 'Take off'}</Button>}
          </div>
        ))}
        {open && c.can.manage && <div style={{ marginTop: 8 }}><Button size="small" onClick={() => setDialog('give')}>Give to a carer</Button></div>}
      </Card>

      {c.notes !== null ? (
        <Card title={`Visits, calls and notes (${c.notes.length})`}>
          {c.notes.length === 0 && <p className={ui.muted}>Nothing logged yet.</p>}
          {c.notes.map((n) => (
            <div key={n.id} style={{ marginBottom: 12 }}>
              <div><strong>{n.kind_label}</strong> <span className={ui.muted}>· {day(n.happened_on)}{n.by ? ` · ${n.by}` : ''}</span></div>
              <div style={{ whiteSpace: 'pre-wrap' }}>{n.body}</div>
            </div>
          ))}
        </Card>
      ) : <p className={ui.muted}>The visits and notes are for the carers and the pastors who give out the case.</p>}

      {dialog === 'note' && options && <NoteDialog c={c} kinds={options.note_kinds} onClose={() => setDialog(null)} onSaved={load} />}
      {dialog === 'edit' && options && <EditDialog c={c} kinds={options.kinds} onClose={() => setDialog(null)} onSaved={load} />}
      {dialog === 'give' && <GiveDialog c={c} onClose={() => setDialog(null)} onSaved={load} />}
      {dialog === 'close' && <CloseDialog c={c} onClose={() => setDialog(null)} onSaved={load} />}
      <ReasonDialog open={dialog === 'reopen'} title={`Reopen ${c.reference}`} what="The case opens again for its carers." submit="Reopen"
        onClose={() => setDialog(null)} onSubmit={async (reason) => { await post(`/api/care-cases/${c.id}/reopen`, { reason }); await load() }} />
    </div>
  )
}

function NoteDialog({ c, kinds, onClose, onSaved }: { c: CareFull; kinds: Record<string, string>; onClose: () => void; onSaved: () => Promise<unknown> }) {
  const [v, setV] = useState({ kind: 'visit', on: today(), body: '', next: c.next_contact_on ?? '' })
  return (
    <FormDialog open title="Log a visit or call" submit="Save" onClose={onClose}
      onSubmit={async () => { await post(`/api/care-cases/${c.id}/notes`, { kind: v.kind, happened_on: v.on, body: v.body, next_contact_on: v.next || null }); await onSaved() }}>
      <Field label="What was it?" required>
        <Select value={v.kind} onChange={(_, x) => setV({ ...v, kind: x.value })}>
          {Object.entries(kinds).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
        </Select>
      </Field>
      <Field label="When" required><Input type="date" value={v.on} max={today()} onChange={(_, x) => setV({ ...v, on: x.value })} /></Field>
      <Field label="What happened" required hint="Kept with the case; it cannot be changed later (add a newer note instead).">
        <Textarea value={v.body} rows={5} onChange={(_, x) => setV({ ...v, body: x.value })} />
      </Field>
      <Field label="Next contact by" hint="Leave empty if none is planned."><Input type="date" value={v.next} onChange={(_, x) => setV({ ...v, next: x.value })} /></Field>
    </FormDialog>
  )
}

function EditDialog({ c, kinds, onClose, onSaved }: { c: CareFull; kinds: Record<string, string>; onClose: () => void; onSaved: () => Promise<unknown> }) {
  const [v, setV] = useState({ kind: c.kind, summary: c.summary, urgent: c.urgent, confidential: c.confidential, next: c.next_contact_on ?? '' })
  return (
    <FormDialog open title={`Change ${c.reference}`} submit="Save" onClose={onClose}
      onSubmit={async () => { await patch(`/api/care-cases/${c.id}`, { kind: v.kind, summary: v.summary, urgent: v.urgent, confidential: v.confidential, next_contact_on: v.next || null }); await onSaved() }}>
      <Field label="What kind of care?" required>
        <Select value={v.kind} onChange={(_, x) => setV({ ...v, kind: x.value })}>
          {Object.entries(kinds).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
        </Select>
      </Field>
      <Field label="What is the need?" required><Textarea value={v.summary} rows={4} onChange={(_, x) => setV({ ...v, summary: x.value })} /></Field>
      <Checkbox label="Urgent" checked={v.urgent} onChange={(_, x) => setV({ ...v, urgent: !!x.checked })} />
      <Checkbox label="Confidential: only its carers and who raised it see it" checked={v.confidential} onChange={(_, x) => setV({ ...v, confidential: !!x.checked })} />
      <Field label="Next contact by"><Input type="date" value={v.next} onChange={(_, x) => setV({ ...v, next: x.value })} /></Field>
    </FormDialog>
  )
}

function GiveDialog({ c, onClose, onSaved }: { c: CareFull; onClose: () => void; onSaved: () => Promise<unknown> }) {
  const [staff, setStaff] = useState<{ id: string; name: string }[] | null>(null)
  const [to, setTo] = useState('')
  useEffect(() => { void get<{ id: string; name: string }[]>(`/api/care-cases/carers?case_id=${c.id}`).then((s) => setStaff(s.filter((x) => !c.carer_rows.some((r) => r.user_id === x.id)))) }, [c])
  return (
    <FormDialog open title={`Give ${c.reference} to a carer`} submit="Give" onClose={onClose}
      onSubmit={async () => { await post(`/api/care-cases/${c.id}/carers`, { user_id: to }); await onSaved() }}>
      <Field label="Carer" required hint="Staff with pastoral care at this assembly. They hear about it through the bell.">
        <Select value={to} onChange={(_, x) => setTo(x.value)}>
          <option value="">{staff === null ? 'Loading…' : staff.length ? 'Choose…' : 'Nobody else may care for people here'}</option>
          {(staff ?? []).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
        </Select>
      </Field>
    </FormDialog>
  )
}

function CloseDialog({ c, onClose, onSaved }: { c: CareFull; onClose: () => void; onSaved: () => Promise<unknown> }) {
  const [outcome, setOutcome] = useState('')
  return (
    <FormDialog open title={`Close ${c.reference}`} submit="Close the case" onClose={onClose}
      onSubmit={async () => { await post(`/api/care-cases/${c.id}/close`, { outcome }); await onSaved() }}>
      <Field label="How did it end?" required><Textarea value={outcome} rows={3} onChange={(_, x) => setOutcome(x.value)} /></Field>
    </FormDialog>
  )
}
