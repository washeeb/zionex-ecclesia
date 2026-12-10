import { Badge, Button, Checkbox, Field, Input, Select, Table, TableBody, TableCell, TableHeader, TableHeaderCell, TableRow } from '@fluentui/react-components'
import { ArrowLeftRegular, PrintRegular } from '@fluentui/react-icons'
import { Card, rememberPage } from '@washeeb/zionex-office-ui'
import { useCallback, useEffect, useState } from 'react'
import { get, patch, post, put } from '../../api'
import { printSheet } from '../../components/sheet'
import { ErrorBar, FormDialog, Loading, PageHeader, useUi } from '../../components/ui'
import { go } from '../../router'
import type { RotaFull } from '../../types'
import { MemberSearch } from './MemberSearch'
import { longDay } from './ServicePlans'

const today = () => new Date().toLocaleDateString('en-CA')

/** One rota: its team, and who serves on each day for the next three months. */
export function RotaDetail({ id }: { id: string }) {
  const ui = useUi()
  const [r, setR] = useState<RotaFull | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [note, setNote] = useState('')
  const [dialog, setDialog] = useState<'team' | 'fill' | 'edit' | { day: string } | null>(null)
  const load = useCallback(() => get<RotaFull>(`/api/rotas/${id}`).then(setR).catch(setError), [id])
  useEffect(() => { void load() }, [load])
  const name = r?.name
  useEffect(() => {
    if (!name) return
    document.title = `${name} · ${document.title.split(' · ').pop()}`
    rememberPage(`/rotas/${id}`, name)
  }, [name, id])
  if (!r) return error ? <ErrorBar error={error} /> : <Loading />
  const act = async (fn: () => Promise<unknown>) => { setError(null); setNote(''); try { await fn(); await load() } catch (e) { setError(e) } }
  const m = r.can.manage
  const print = () => printSheet(r.name, [`${r.unit.name}${r.department ? ` · ${r.department.name}` : ''}`], ['Day', 'Name', 'Phone', 'Duty'],
    r.days.flatMap((d) => d.slots.filter((s) => s.status !== 'declined').map((s) => [longDay(d.on), s.member.name, s.member.phone ?? '', s.duty ?? ''])))

  return (
    <div className={ui.page}>
      <div><Button appearance="subtle" icon={<ArrowLeftRegular />} onClick={() => go('/rotas')}>Rotas</Button></div>
      <PageHeader title={r.name} intro={`${r.unit.name}${r.department ? ` · ${r.department.name}` : ''} · ${r.weekday != null ? `${r.weekdays[r.weekday]}s, ` : ''}${r.per_day} each time${r.is_active ? '' : ' · closed'}`}
        actions={<div className={ui.row}>
          {m && r.is_active && <Button appearance="primary" onClick={() => setDialog('fill')} disabled={r.weekday == null || r.team.length === 0}>Fill the coming weeks</Button>}
          {m && r.is_active && <Button onClick={() => setDialog({ day: today() })}>Put someone down</Button>}
          {m && <Button onClick={() => setDialog('edit')}>Change</Button>}
          <Button icon={<PrintRegular />} onClick={print} disabled={r.days.length === 0}>Print</Button>
        </div>} />
      <ErrorBar error={error} />
      {note && <p role="status"><strong>{note}</strong></p>}
      <Card title="Who serves when">
        {r.days.length === 0 ? <p className={ui.muted}>Nobody is down yet. {m && r.weekday != null && 'Put people on the team, then fill the coming weeks.'}</p> : (
          <Table size="small" className={ui.wide}>
            <TableHeader><TableRow><TableHeaderCell>Day</TableHeaderCell><TableHeaderCell>Who</TableHeaderCell><TableHeaderCell>Duty</TableHeaderCell>
              <TableHeaderCell>Status</TableHeaderCell><TableHeaderCell /></TableRow></TableHeader>
            <TableBody>{r.days.flatMap((d) => d.slots.map((s, i) => (
              <TableRow key={s.id}>
                <TableCell>{i === 0 && <strong>{longDay(d.on)}</strong>}</TableCell>
                <TableCell>{s.member.name}{s.member.phone && <span className={ui.muted}> · {s.member.phone}</span>}</TableCell>
                <TableCell>{s.duty ?? ''}</TableCell>
                <TableCell>{m ? (
                  <Select size="small" aria-label={`${s.member.name} on ${longDay(d.on)}`} value={s.status}
                    onChange={(_, x) => void act(() => put(`/api/rota-slots/${s.id}/status`, { status: x.value }))}>
                    {Object.entries(r.statuses).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
                  </Select>) : s.status === 'declined' ? <Badge appearance="tint" color="danger">Cannot come</Badge> : r.statuses[s.status]}</TableCell>
                <TableCell>{m && <Button size="small" appearance="subtle" onClick={() => void act(() => post(`/api/rota-slots/${s.id}/remove`))}>Take off</Button>}</TableCell>
              </TableRow>
            )))}</TableBody>
          </Table>
        )}
      </Card>
      <Card title={`The team (${r.team.length})`} actions={m ? <Button size="small" onClick={() => setDialog('team')}>Add to the team</Button> : undefined}>
        {r.team.length === 0 ? <p className={ui.muted}>Nobody yet.</p> : (
          <Table size="small" className={ui.wide}>
            <TableHeader><TableRow><TableHeaderCell>Name</TableHeaderCell><TableHeaderCell>Phone</TableHeaderCell><TableHeaderCell>Served</TableHeaderCell><TableHeaderCell /></TableRow></TableHeader>
            <TableBody>{r.team.map((t) => (
              <TableRow key={t.id}>
                <TableCell><a href={`/app/members/${t.id}`} onClick={(e) => { e.preventDefault(); go(`/members/${t.id}`) }}>{t.name}</a>
                  {!t.active && <> <Badge appearance="tint">Not active</Badge></>}</TableCell>
                <TableCell>{t.phone ?? ''}</TableCell>
                <TableCell>{t.served ? `${t.served}× · last ${longDay(t.last!)}` : 'Not yet'}</TableCell>
                <TableCell>{m && <Button size="small" appearance="subtle" onClick={() => void act(() => post(`/api/rotas/${r.id}/team/${t.id}/remove`))}>Off the team</Button>}</TableCell>
              </TableRow>
            ))}</TableBody>
          </Table>
        )}
      </Card>

      {dialog === 'team' && <TeamDialog r={r} onClose={() => setDialog(null)} onSaved={(n) => { setNote(n); void load() }} />}
      {dialog === 'fill' && <FillDialog r={r} onClose={() => setDialog(null)} onSaved={(n) => { setNote(n); void load() }} />}
      {dialog === 'edit' && <EditDialog r={r} onClose={() => setDialog(null)} onSaved={() => void load()} />}
      {dialog && typeof dialog === 'object' && <AssignDialog r={r} day={dialog.day} onClose={() => setDialog(null)} onSaved={(n) => { setNote(n); void load() }} />}
    </div>
  )
}

function TeamDialog({ r, onClose, onSaved }: { r: RotaFull; onClose: () => void; onSaved: (note: string) => void }) {
  const [who, setWho] = useState<{ id: string; name: string } | null>(null)
  const [dept, setDept] = useState(false)
  return (
    <FormDialog open title="Add to the team" submit="Add" onClose={onClose}
      onSubmit={async () => {
        if (!dept && !who) throw new Error('Choose someone first.')
        const x = await post<{ added: number }>(`/api/rotas/${r.id}/team`, dept ? { department: true } : { member_ids: [who!.id] })
        onSaved(x.added ? `${x.added} added to the team.` : 'They were on the team already.')
      }}>
      {r.department && <Checkbox label={`Everyone serving in ${r.department.name} at ${r.unit.name}`} checked={dept} onChange={(_, x) => setDept(!!x.checked)} />}
      {!dept && <MemberSearch url={`/api/rotas/${r.id}/people`} label="A member" hint={`Members of ${r.unit.name}.`} value={who} onChange={setWho} />}
    </FormDialog>
  )
}

function FillDialog({ r, onClose, onSaved }: { r: RotaFull; onClose: () => void; onSaved: (note: string) => void }) {
  const [from, setFrom] = useState(today())
  const [weeks, setWeeks] = useState('8')
  return (
    <FormDialog open title="Fill the coming weeks" submit="Fill" onClose={onClose}
      onSubmit={async () => {
        const x = await post<{ added: number }>(`/api/rotas/${r.id}/fill`, { from, weeks: Number(weeks) })
        onSaved(x.added ? `${x.added} put down.` : 'Every day was already full.')
      }}>
      <p>Each {r.weekday != null ? r.weekdays[r.weekday] : 'day'} gets {r.per_day} from the team, in turn: those who served least, and longest ago, first.
        Days already full are left as they are, and nobody is put down twice on one day at {r.unit.name}.</p>
      <Field label="From" required><Input type="date" value={from} onChange={(_, x) => setFrom(x.value)} /></Field>
      <Field label="Weeks" required><Input type="number" min={1} max={26} value={weeks} onChange={(_, x) => setWeeks(x.value)} /></Field>
    </FormDialog>
  )
}

function AssignDialog({ r, day, onClose, onSaved }: { r: RotaFull; day: string; onClose: () => void; onSaved: (note: string) => void }) {
  const [on, setOn] = useState(day)
  const [who, setWho] = useState<{ id: string; name: string } | null>(null)
  const [duty, setDuty] = useState('')
  return (
    <FormDialog open title="Put someone down" submit="Save" onClose={onClose}
      onSubmit={async () => {
        if (!who) throw new Error('Choose someone first.')
        const x = await post<{ also: string[] }>(`/api/rotas/${r.id}/slots`, { member_id: who.id, on, duty: duty || null })
        onSaved(x.also.length ? `${who.name} is also on ${x.also.join(', ')} that day.` : '')
      }}>
      <Field label="Day" required><Input type="date" value={on} onChange={(_, x) => setOn(x.value)} /></Field>
      <MemberSearch url={`/api/rotas/${r.id}/people`} label="Who" hint={`Members of ${r.unit.name}, on the team or standing in.`} value={who} onChange={setWho} />
      <Field label="Duty" hint="Door, Camera, Lead vocals…"><Input value={duty} onChange={(_, x) => setDuty(x.value)} maxLength={60} /></Field>
    </FormDialog>
  )
}

function EditDialog({ r, onClose, onSaved }: { r: RotaFull; onClose: () => void; onSaved: () => void }) {
  const [d, setD] = useState({ name: r.name, weekday: r.weekday != null ? String(r.weekday) : '', per_day: String(r.per_day), is_active: r.is_active })
  return (
    <FormDialog open title={`Change ${r.name}`} submit="Save" onClose={onClose}
      onSubmit={async () => { await patch(`/api/rotas/${r.id}`, { ...d, weekday: d.weekday === '' ? null : Number(d.weekday), per_day: Number(d.per_day) }); onSaved() }}>
      <Field label="Name" required><Input value={d.name} onChange={(_, x) => setD({ ...d, name: x.value })} maxLength={100} /></Field>
      <Field label="Day"><Select value={d.weekday} onChange={(_, x) => setD({ ...d, weekday: x.value })}>{r.weekdays.map((x, i) => <option key={x} value={String(i)}>{x}s</option>)}<option value="">Any day</option></Select></Field>
      <Field label="People each time" required><Input type="number" min={1} max={50} value={d.per_day} onChange={(_, x) => setD({ ...d, per_day: x.value })} /></Field>
      <Checkbox label="In use" checked={d.is_active} onChange={(_, x) => setD({ ...d, is_active: !!x.checked })} />
    </FormDialog>
  )
}
