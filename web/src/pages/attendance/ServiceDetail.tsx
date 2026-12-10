import { Badge, Button, Field, Input, Table, TableBody, TableCell, TableHeader, TableHeaderCell, TableRow } from '@fluentui/react-components'
import { ArrowLeftRegular } from '@fluentui/react-icons'
import { Card, Figures, rememberPage } from '@washeeb/zionex-office-ui'
import { useCallback, useEffect, useState } from 'react'
import { get, post, put } from '../../api'
import { ErrorBar, FormDialog, Loading, PageHeader, ReasonDialog, useUi } from '../../components/ui'
import { go } from '../../router'
import type { ServiceFull } from '../../types'
import { useDeskService, when } from './ServicePicker'

const HOW: Record<string, string> = { card: 'Member card', name: 'By name', children: 'Children\'s check-in' }
const time = (iso: string) => new Date(iso).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' })

/** One service: its figures, who was there, the children, the headcount, and closing it. */
export function ServiceDetail({ id }: { id: string }) {
  const ui = useUi()
  const [s, setS] = useState<ServiceFull | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [dialog, setDialog] = useState<'headcount' | 'reopen' | { remove: string } | null>(null)
  const [, setDesk] = useDeskService()
  const load = useCallback(() => get<ServiceFull>(`/api/services/${id}`).then(setS).catch(setError), [id])
  useEffect(() => { void load() }, [load])
  const label = s ? `${s.name}, ${when(s)}` : null
  useEffect(() => { if (label) rememberPage(`/services/${id}`, label) }, [label, id])
  if (!s) return error ? <ErrorBar error={error} /> : <Loading />
  const open = s.status === 'open'
  const act = async (fn: () => Promise<ServiceFull>) => { setError(null); try { setS(await fn()) } catch (e) { setError(e) } }
  const desk = (path: string) => { setDesk(s.id); go(path) }

  return (
    <div className={ui.page}>
      <div><Button appearance="subtle" icon={<ArrowLeftRegular />} onClick={() => go('/services')}>Services</Button></div>
      <PageHeader title={s.name} intro={`${s.unit.name} · ${when(s)} · ${open ? 'open' : `closed${s.closed_by ? ` by ${s.closed_by}` : ''}`}`}
        actions={s.can.record && (
          <div className={ui.row}>
            {open && <Button appearance="primary" onClick={() => desk('/check-in')}>Check people in</Button>}
            {open && s.can.children && <Button onClick={() => desk('/children')}>Children's check-in</Button>}
            <Button onClick={() => setDialog('headcount')}>Headcount</Button>
            {open ? <Button onClick={() => void act(() => post<ServiceFull>(`/api/services/${s.id}/close`))}>Close the service</Button>
              : <Button onClick={() => setDialog('reopen')}>Reopen</Button>}
          </div>
        )} />
      <ErrorBar error={error} />
      <Figures items={[
        { label: 'Checked in', value: s.checked_in }, { label: 'First-timers', value: s.first_timers },
        ...(s.has_children ? [{ label: 'Children', value: s.children }] : []),
        { label: 'Headcount', value: s.headcount ?? '–' },
      ]} />

      <Card title={`Who was there (${s.attendees.filter((a) => !a.removed).length})`}>
        {s.attendees.length === 0 ? <p className={ui.muted}>Nobody checked in.</p> : (
          <Table size="small" className={ui.wide}>
            <TableHeader><TableRow>
              <TableHeaderCell>Name</TableHeaderCell><TableHeaderCell>Stage</TableHeaderCell><TableHeaderCell>How</TableHeaderCell>
              <TableHeaderCell>At</TableHeaderCell><TableHeaderCell>By</TableHeaderCell><TableHeaderCell />
            </TableRow></TableHeader>
            <TableBody>
              {s.attendees.map((a) => (
                <TableRow key={a.id} style={a.removed ? { textDecoration: 'line-through', opacity: 0.6 } : undefined}>
                  <TableCell><a href={`/app/members/${a.member.id}`} onClick={(e) => { e.preventDefault(); go(`/members/${a.member.id}`) }}>{a.member.name}</a>
                    {a.member.first_visit && <> <Badge appearance="tint" color="warning">First visit</Badge></>}</TableCell>
                  <TableCell>{a.member.stage}</TableCell>
                  <TableCell>{HOW[a.how] ?? a.how}</TableCell>
                  <TableCell>{time(a.at)}</TableCell>
                  <TableCell>{a.by}</TableCell>
                  <TableCell>{open && s.can.record && !a.removed && a.how !== 'children' && (
                    <Button size="small" appearance="subtle" onClick={() => setDialog({ remove: a.id })}>Take off</Button>)}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        )}
      </Card>

      {s.has_children && (
        <Card title={`Children (${s.children_in.length})`}>
          {s.children_in.length === 0 && <p className={ui.muted}>No children checked in.</p>}
          {s.children_in.map((c) => (
            <div key={c.id}>{c.child.name} <span className={ui.muted}>· {c.room} · in {time(c.at)} (brought by {c.brought_by})
              {c.status === 'collected' ? ` · out ${c.collected_at ? time(c.collected_at) : ''} with ${c.collected_by_name ?? 'someone'}${c.code_matched === false ? ', without the code' : ''}` : ''}</span>
              {c.status === 'in' && <> <Badge color="warning">Still in</Badge></>}</div>
          ))}
        </Card>
      )}

      {dialog === 'headcount' && <Headcount s={s} onClose={() => setDialog(null)}
        onSave={async (b) => setS(await put<ServiceFull>(`/api/services/${s.id}/headcount`, b))} />}
      {dialog === 'reopen' && <ReasonDialog open title="Reopen the service" what="To correct who was there." submit="Reopen" onClose={() => setDialog(null)}
        onSubmit={async (reason) => setS(await post<ServiceFull>(`/api/services/${s.id}/reopen`, { reason }))} />}
      {dialog && typeof dialog === 'object' && <ReasonDialog open title="Take this check-in off" what="It stays on the list, crossed out." submit="Take off"
        onClose={() => setDialog(null)} onSubmit={async (reason) => { await post(`/api/attendances/${dialog.remove}/remove`, { reason }); await load() }} />}
    </div>
  )
}

function Headcount({ s, onClose, onSave }: { s: ServiceFull; onClose: () => void; onSave: (b: object) => Promise<void> }) {
  const [v, setV] = useState({ adults: s.headcount_adults?.toString() ?? '', children: s.headcount_children?.toString() ?? '' })
  const n = (x: string) => (x.trim() === '' ? null : Number(x))
  return (
    <FormDialog open title="Headcount" submit="Save" onClose={onClose} onSubmit={() => onSave({ adults: n(v.adults), children: n(v.children) })}>
      <p>The ushers' count of everyone in the hall, whether they were checked in or not.</p>
      <Field label="Adults"><Input type="number" min={0} value={v.adults} onChange={(_, x) => setV({ ...v, adults: x.value })} /></Field>
      <Field label="Children"><Input type="number" min={0} value={v.children} onChange={(_, x) => setV({ ...v, children: x.value })} /></Field>
    </FormDialog>
  )
}
