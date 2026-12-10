import { Badge, Button, Checkbox, Field, Input, Select, Table, TableBody, TableCell, TableHeader, TableHeaderCell, TableRow } from '@fluentui/react-components'
import { ArrowLeftRegular, SearchRegular } from '@fluentui/react-icons'
import { Card, Figures, rememberPage } from '@washeeb/zionex-office-ui'
import { useCallback, useEffect, useState } from 'react'
import { get, post, put } from '../../api'
import { ErrorBar, FormDialog, Loading, PageHeader, useUi } from '../../components/ui'
import { go } from '../../router'
import type { GroupFull, GroupPerson, Register } from '../../types'

const today = () => new Date().toLocaleDateString('en-CA')
const day = (d: string) => new Date(`${d}T00:00:00`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' })

/** One group: who is in it and their roles, its meetings, and the register. */
export function GroupDetail({ id }: { id: string }) {
  const ui = useUi()
  const [g, setG] = useState<GroupFull | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [dialog, setDialog] = useState<'add' | { register: string } | { leave: GroupPerson } | null>(null)
  const load = useCallback(() => get<GroupFull>(`/api/groups/${id}`).then(setG).catch(setError), [id])
  useEffect(() => { void load() }, [load])
  const name = g?.name
  useEffect(() => {
    if (!name) return
    document.title = `${name} · ${document.title.split(' · ').pop()}`
    rememberPage(`/groups/${id}`, name)
  }, [name, id])
  if (!g) return error ? <ErrorBar error={error} /> : <Loading />
  const act = async (fn: () => Promise<unknown>) => { setError(null); try { await fn(); await load() } catch (e) { setError(e) } }
  const last = g.meetings[0]

  return (
    <div className={ui.page}>
      <div><Button appearance="subtle" icon={<ArrowLeftRegular />} onClick={() => go('/groups')}>Groups</Button></div>
      <PageHeader title={g.name} intro={`${g.kind_label} · ${g.unit.name}${g.department ? ` · ${g.department.name}` : ''}${g.is_active ? '' : ' · closed'}`}
        actions={<div className={ui.row}>
          {g.can.record && <Button appearance="primary" onClick={() => setDialog({ register: today() })}>Take the register</Button>}
          {g.can.manage && g.is_active && <Button onClick={() => setDialog('add')}>Add someone</Button>}
        </div>} />
      <ErrorBar error={error} />
      <Figures items={[
        { label: 'People', value: g.members.length },
        { label: 'Meetings recorded', value: g.meetings.length },
        { label: last ? `Came on ${day(last.held_on)}` : 'Last meeting', value: last ? `${last.present} + ${last.visitors} visitors` : '–' },
      ]} />

      <Card title={`Who is in it (${g.members.length})`}>
        {g.members.length === 0 ? <p className={ui.muted}>Nobody yet.</p> : (
          <Table size="small" className={ui.wide}>
            <TableHeader><TableRow>
              <TableHeaderCell>Name</TableHeaderCell><TableHeaderCell>Role</TableHeaderCell><TableHeaderCell>Phone</TableHeaderCell>
              <TableHeaderCell>Since</TableHeaderCell><TableHeaderCell>{g.rate_of ? `Came (last ${g.rate_of})` : 'Came'}</TableHeaderCell><TableHeaderCell />
            </TableRow></TableHeader>
            <TableBody>
              {g.members.map((p) => (
                <TableRow key={p.id}>
                  <TableCell><a href={`/app/members/${p.member.id}`} onClick={(e) => { e.preventDefault(); go(`/members/${p.member.id}`) }}>{p.member.name}</a></TableCell>
                  <TableCell>{g.can.manage ? (
                    <Select size="small" aria-label={`Role of ${p.member.name}`} value={p.role} onChange={(_, x) => void act(() => put(`/api/group-members/${p.id}/role`, { role: x.value }))}>
                      {Object.entries(g.roles).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
                    </Select>) : p.role !== 'member' ? <Badge appearance="tint" color="brand">{p.role_label}</Badge> : p.role_label}</TableCell>
                  <TableCell>{p.member.phone ?? ''}</TableCell>
                  <TableCell>{day(p.joined_on)}</TableCell>
                  <TableCell>{g.rate_of ? `${p.present} of ${g.rate_of}` : ''}{p.last_seen ? <span className={ui.muted}> · last {day(p.last_seen)}</span> : ''}</TableCell>
                  <TableCell>{g.can.manage && <Button size="small" appearance="subtle" onClick={() => setDialog({ leave: p })}>Left</Button>}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        )}
      </Card>

      <Card title="Meetings">
        {g.meetings.length === 0 ? <p className={ui.muted}>No meetings recorded yet.</p> : g.meetings.map((m) => (
          <div key={m.id} className={ui.row}>
            <span><strong>{day(m.held_on)}</strong>{m.topic ? ` · ${m.topic}` : ''} <span className={ui.muted}>· {m.present} of the group{m.visitors ? `, ${m.visitors} visitors` : ''}</span></span>
            {g.can.record && <Button size="small" appearance="subtle" onClick={() => setDialog({ register: m.held_on })}>Correct</Button>}
          </div>
        ))}
      </Card>

      {g.former.length > 0 && (
        <Card title={`Who was in it before (${g.former.length})`}>
          {g.former.map((p) => <div key={p.id}>{p.member.name} <span className={ui.muted}>· {p.role_label} · {day(p.joined_on)} to {p.left_on ? day(p.left_on) : ''}</span></div>)}
        </Card>
      )}

      {dialog === 'add' && <AddPerson g={g} onClose={() => setDialog(null)} onSaved={load} />}
      {dialog && typeof dialog === 'object' && 'register' in dialog && <RegisterDialog g={g} on={dialog.register} onClose={() => setDialog(null)} onSaved={load} />}
      {dialog && typeof dialog === 'object' && 'leave' in dialog && <LeaveDialog p={dialog.leave} onClose={() => setDialog(null)} onSaved={load} />}
    </div>
  )
}

function AddPerson({ g, onClose, onSaved }: { g: GroupFull; onClose: () => void; onSaved: () => Promise<unknown> }) {
  const ui = useUi()
  const [q, setQ] = useState('')
  const [found, setFound] = useState<{ id: string; name: string; reference: string; unit: string }[]>([])
  const [chosen, setChosen] = useState<{ id: string; name: string } | null>(null)
  const [role, setRole] = useState('member')
  const [since, setSince] = useState(today())
  useEffect(() => {
    if (q.trim().length < 2) { setFound([]); return }
    const t = setTimeout(() => { void get<typeof found>(`/api/groups/${g.id}/candidates?q=${encodeURIComponent(q.trim())}`).then(setFound).catch(() => setFound([])) }, 250)
    return () => clearTimeout(t)
  }, [q, g.id])
  return (
    <FormDialog open title={`Add someone to ${g.name}`} submit="Add" onClose={onClose}
      onSubmit={async () => { if (!chosen) throw new Error('Choose the member first.'); await post(`/api/groups/${g.id}/members`, { member_id: chosen.id, role, joined_on: since }); await onSaved() }}>
      {chosen ? <p>Adding <strong>{chosen.name}</strong> <Button size="small" appearance="subtle" onClick={() => setChosen(null)}>Someone else</Button></p> : (
        <>
          <Field label="Member" hint={`Members at ${g.unit.name} or a place under it.`}>
            <Input contentBefore={<SearchRegular />} value={q} onChange={(_, d) => setQ(d.value)} placeholder="Name, number or phone" />
          </Field>
          {found.map((m) => (
            <div key={m.id} className={ui.row}>
              <Button size="small" onClick={() => setChosen({ id: m.id, name: m.name })}>Choose</Button>
              <span>{m.name} <span className={ui.muted}>· {m.reference} · {m.unit}</span></span>
            </div>
          ))}
        </>
      )}
      <Field label="Role"><Select value={role} onChange={(_, x) => setRole(x.value)}>{Object.entries(g.roles).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></Field>
      <Field label="In the group since"><Input type="date" value={since} max={today()} onChange={(_, x) => setSince(x.value)} /></Field>
    </FormDialog>
  )
}

function RegisterDialog({ g, on, onClose, onSaved }: { g: GroupFull; on: string; onClose: () => void; onSaved: () => Promise<unknown> }) {
  const ui = useUi()
  const [held, setHeld] = useState(on)
  const [r, setR] = useState<Register | null>(null)
  const [present, setPresent] = useState<string[]>([])
  const [v, setV] = useState({ topic: '', visitors: '0' })
  useEffect(() => {
    void get<Register>(`/api/groups/${g.id}/register?on=${held}`).then((x) => { setR(x); setPresent(x.present); setV({ topic: x.topic ?? '', visitors: String(x.visitors) }) })
  }, [g.id, held])
  return (
    <FormDialog open title={`Register: ${g.name}`} submit="Save the register" onClose={onClose}
      onSubmit={async () => { await post(`/api/groups/${g.id}/meetings`, { held_on: held, topic: v.topic || null, visitors: Number(v.visitors) || 0, present }); await onSaved() }}>
      <Field label="Met on" required><Input type="date" value={held} max={today()} onChange={(_, x) => setHeld(x.value)} /></Field>
      {r?.recorded && <p className={ui.muted}>Already recorded for this day: saving corrects it.</p>}
      <Field label="Topic"><Input value={v.topic} onChange={(_, x) => setV({ ...v, topic: x.value })} /></Field>
      {/* A group of checkboxes, not a Field: a Field gives its one control an id, and every checkbox in it would share it. */}
      <div role="group" aria-label="Who came" className={ui.form} style={{ gap: 0 }}>
        <strong>Who came ({present.length} of {r?.people.length ?? 0})</strong>
        {r === null ? <Loading /> : r.people.length === 0 ? <p className={ui.muted}>Nobody was in the group on that day.</p> : r.people.map((p) => (
          <Checkbox key={p.id} label={p.name} checked={present.includes(p.id)} onChange={(_, x) => setPresent(x.checked ? [...present, p.id] : present.filter((i) => i !== p.id))} />
        ))}
      </div>
      <Field label="Visitors" hint="People not in the group who came."><Input type="number" min={0} value={v.visitors} onChange={(_, x) => setV({ ...v, visitors: x.value })} /></Field>
    </FormDialog>
  )
}

function LeaveDialog({ p, onClose, onSaved }: { p: GroupPerson; onClose: () => void; onSaved: () => Promise<unknown> }) {
  const [on, setOn] = useState(today())
  return (
    <FormDialog open title={`${p.member.name} left the group`} submit="Save" onClose={onClose}
      onSubmit={async () => { await post(`/api/group-members/${p.id}/leave`, { left_on: on }); await onSaved() }}>
      <p>They stay in the group's history and its past registers.</p>
      <Field label="Left on" required><Input type="date" value={on} max={today()} onChange={(_, x) => setOn(x.value)} /></Field>
    </FormDialog>
  )
}
