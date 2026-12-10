import { Button, Field, Input, MessageBar, MessageBarBody, Table, TableBody, TableCell, TableHeader, TableHeaderCell, TableRow } from '@fluentui/react-components'
import { useCallback, useEffect, useState } from 'react'
import { get } from '../api'
import { ExportMenu } from '@washeeb/zionex-office-ui'
import { ErrorBar, Loading, PageHeader, useUi } from '../components/ui'

type Event = { seq: number; actor_name: string; source: string; action: string; subject_type: string; changes: Record<string, unknown>; reason: string | null; ip: string | null; occurred_at: string }
type Page = { events: Event[]; next_before_seq: number | null }

function describe(changes: Record<string, unknown>): string {
  // Raw ids mean nothing to a reader; the names beside them carry the meaning.
  return Object.entries(changes ?? {}).filter(([k]) => k !== 'id' && !k.endsWith('_id')).map(([k, v]) => {
    if (Array.isArray(v) && v.length === 2) return `${k}: ${fmt(v[0])} → ${fmt(v[1])}`
    return `${k}: ${fmt(v)}`
  }).join('; ')
}
const fmt = (v: unknown) => (v === null || v === undefined ? '—' : typeof v === 'object' ? JSON.stringify(v) : String(v))

export function Audit() {
  const ui = useUi()
  const [filter, setFilter] = useState({ action: '', from: '', to: '' })
  const [events, setEvents] = useState<Event[] | null>(null)
  const [next, setNext] = useState<number | null>(null)
  const [check, setCheck] = useState<{ ok: boolean; checked: number; problem: string | null } | null>(null)
  const [error, setError] = useState<unknown>(null)
  const query = (before?: number) => {
    const q = new URLSearchParams()
    if (filter.action) q.set('action', filter.action)
    if (filter.from) q.set('from', filter.from)
    if (filter.to) q.set('to', filter.to)
    if (before) q.set('before_seq', String(before))
    return `/api/audit?${q.toString()}`
  }
  const load = useCallback((more?: number) => get<Page>(query(more)).then((p) => {
    setEvents((old) => (more ? [...(old ?? []), ...p.events] : p.events))
    setNext(p.next_before_seq)
  }).catch(setError), [filter]) // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { void load() }, []) // eslint-disable-line react-hooks/exhaustive-deps

  return (
    <div className={ui.page}>
      <PageHeader title="Audit trail" intro="Every change and sign-in, newest first. Rows are chained: nobody can alter or remove one without it showing."
        actions={<>
          <ExportMenu url="/api/export/audit" name="audit-trail" total={null} formats={['xlsx', 'csv']}
            query={new URLSearchParams(Object.entries(filter).filter(([, v]) => v)).toString()} />
          <Button onClick={() => void get<typeof check>('/api/audit/verify').then(setCheck).catch(setError)}>Check nothing was altered</Button>
        </>} />
      {check && <MessageBar intent={check.ok ? 'success' : 'error'}><MessageBarBody>
        {check.ok ? `All ${check.checked} entries are intact.` : `Problem found: ${check.problem}`}</MessageBarBody></MessageBar>}
      <ErrorBar error={error} />
      <form className={ui.row} onSubmit={(e) => { e.preventDefault(); void load() }}>
        <Field label="What (starts with)"><Input value={filter.action} onChange={(_, d) => setFilter({ ...filter, action: d.value })} placeholder="staff., auth., church_unit." /></Field>
        <Field label="From"><Input type="date" value={filter.from} onChange={(_, d) => setFilter({ ...filter, from: d.value })} /></Field>
        <Field label="To"><Input type="date" value={filter.to} onChange={(_, d) => setFilter({ ...filter, to: d.value })} /></Field>
        <Button type="submit" style={{ alignSelf: 'flex-end' }}>Show</Button>
      </form>
      {!events ? <Loading /> : (
        <div className={ui.card}>
          <Table size="small" className={ui.wide}>
            <TableHeader><TableRow><TableHeaderCell style={{ width: 170 }}>When</TableHeaderCell><TableHeaderCell style={{ width: 160 }}>Who</TableHeaderCell><TableHeaderCell style={{ width: 200 }}>What</TableHeaderCell>
              <TableHeaderCell>Details</TableHeaderCell></TableRow></TableHeader>
            <TableBody>
              {events.map((e) => (
                <TableRow key={e.seq}>
                  <TableCell>{new Date(e.occurred_at + 'Z').toLocaleString()}</TableCell>
                  <TableCell>{e.actor_name}<div className={ui.muted}>{e.source}{e.ip && ` · ${e.ip}`}</div></TableCell>
                  <TableCell style={{ overflowWrap: 'anywhere' }}>{e.action}</TableCell>
                  <TableCell style={{ overflowWrap: 'anywhere' }}>{describe(e.changes)}{e.reason && <div className={ui.muted}>Reason: {e.reason}</div>}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
          {next && <Button onClick={() => void load(next)}>Show older</Button>}
        </div>
      )}
    </div>
  )
}
