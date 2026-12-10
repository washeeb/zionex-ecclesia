import { Badge, Button, Checkbox, Field, Input, Select, Table, TableBody, TableCell, TableHeader, TableHeaderCell, TableRow } from '@fluentui/react-components'
import { AddRegular } from '@fluentui/react-icons'
import { Card } from '@washeeb/zionex-office-ui'
import { useCallback, useEffect, useState } from 'react'
import { get, patch, post } from '../../api'
import { ErrorBar, FormDialog, Loading, PageHeader, ReasonDialog, useUi } from '../../components/ui'
import type { Room, ServiceTimeRow, Today } from '../../types'

const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday']
type Edit = { kind: 'time'; row: ServiceTimeRow | null } | { kind: 'room'; row: Room | null } | { kind: 'close' | 'reopen'; what: 'service-times' | 'child-rooms'; id: string }

/** Each assembly's regular services (so the desk can start them on the day) and its children's rooms. */
export function AttendanceSetupPage() {
  const ui = useUi()
  const [times, setTimes] = useState<ServiceTimeRow[] | null>(null)
  const [rooms, setRooms] = useState<Room[] | null>(null)
  const [assemblies, setAssemblies] = useState<Today['assemblies']>([])
  const [error, setError] = useState<unknown>(null)
  const [edit, setEdit] = useState<Edit | null>(null)
  const load = useCallback(async () => {
    try {
      const [t, r, d] = await Promise.all([get<ServiceTimeRow[]>('/api/service-times'), get<Room[]>('/api/child-rooms'), get<Today>('/api/services/today')])
      setTimes(t); setRooms(r); setAssemblies(d.assemblies)
    } catch (e) { setError(e) }
  }, [])
  useEffect(() => { void load() }, [load])
  if (!times || !rooms) return error ? <ErrorBar error={error} /> : <Loading />
  const close = () => setEdit(null)
  const ages = (r: Room) => (r.min_age === null && r.max_age === null ? 'Any age' : `${r.min_age ?? 0} to ${r.max_age ?? 18}`)

  return (
    <div className={ui.page}>
      <PageHeader title="Service times & rooms" intro="The regular services of each assembly, started at the check-in desk on the day, and the rooms children are checked into." />
      <ErrorBar error={error} />
      <Card title="Regular services" actions={<Button icon={<AddRegular />} onClick={() => setEdit({ kind: 'time', row: null })}>Add a service time</Button>}>
        {times.length === 0 ? <p className={ui.muted}>None yet. Add Sunday's services, the midweek service and the like.</p> : (
          <Table size="small" className={ui.wide}>
            <TableHeader><TableRow><TableHeaderCell>Assembly</TableHeaderCell><TableHeaderCell>Service</TableHeaderCell><TableHeaderCell>When</TableHeaderCell>
              <TableHeaderCell>Children</TableHeaderCell><TableHeaderCell /></TableRow></TableHeader>
            <TableBody>
              {times.map((t) => (
                <TableRow key={t.id}>
                  <TableCell>{t.unit.name}</TableCell>
                  <TableCell>{t.name} {!t.is_active && <Badge appearance="outline">Closed</Badge>}</TableCell>
                  <TableCell>{t.day}, {t.starts_at}</TableCell>
                  <TableCell>{t.has_children ? 'Check-in' : ''}</TableCell>
                  <TableCell>{t.can_change && <div className={ui.row}>
                    <Button size="small" onClick={() => setEdit({ kind: 'time', row: t })}>Change</Button>
                    <Button size="small" appearance="subtle" onClick={() => setEdit({ kind: t.is_active ? 'close' : 'reopen', what: 'service-times', id: t.id })}>
                      {t.is_active ? 'Close' : 'Reopen'}</Button>
                  </div>}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        )}
      </Card>
      <Card title="Children's rooms" actions={<Button icon={<AddRegular />} onClick={() => setEdit({ kind: 'room', row: null })}>Add a room</Button>}>
        {rooms.length === 0 ? <p className={ui.muted}>None yet. Add the nursery, the toddlers, the juniors and so on, with the ages they take.</p> : (
          <Table size="small" className={ui.wide}>
            <TableHeader><TableRow><TableHeaderCell>Assembly</TableHeaderCell><TableHeaderCell>Room</TableHeaderCell><TableHeaderCell>Ages</TableHeaderCell>
              <TableHeaderCell>Holds</TableHeaderCell><TableHeaderCell /></TableRow></TableHeader>
            <TableBody>
              {rooms.map((r) => (
                <TableRow key={r.id}>
                  <TableCell>{r.unit.name}</TableCell>
                  <TableCell>{r.name} {!r.is_active && <Badge appearance="outline">Closed</Badge>}</TableCell>
                  <TableCell>{ages(r)}</TableCell>
                  <TableCell>{r.capacity ?? 'No limit'}</TableCell>
                  <TableCell>{r.can_change && <div className={ui.row}>
                    <Button size="small" onClick={() => setEdit({ kind: 'room', row: r })}>Change</Button>
                    <Button size="small" appearance="subtle" onClick={() => setEdit({ kind: r.is_active ? 'close' : 'reopen', what: 'child-rooms', id: r.id })}>
                      {r.is_active ? 'Close' : 'Reopen'}</Button>
                  </div>}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        )}
      </Card>
      {edit?.kind === 'time' && <TimeDialog row={edit.row} assemblies={assemblies} onClose={close} onSaved={load} />}
      {edit?.kind === 'room' && <RoomDialog row={edit.row} assemblies={assemblies} onClose={close} onSaved={load} />}
      {(edit?.kind === 'close' || edit?.kind === 'reopen') && (
        <ReasonDialog open title={edit.kind === 'close' ? 'Close it' : 'Reopen it'} what={edit.kind === 'close' ? 'It is kept, and can be reopened.' : 'It can be used again.'}
          submit={edit.kind === 'close' ? 'Close' : 'Reopen'} onClose={close}
          onSubmit={async (reason) => { await post(`/api/${edit.what}/${edit.id}/${edit.kind}`, { reason }); await load() }} />
      )}
    </div>
  )
}

function TimeDialog({ row, assemblies, onClose, onSaved }: { row: ServiceTimeRow | null; assemblies: Today['assemblies']; onClose: () => void; onSaved: () => Promise<void> }) {
  const [v, setV] = useState({ unit_id: row?.unit.id ?? (assemblies.length === 1 ? assemblies[0].id : ''), name: row?.name ?? '', weekday: String(row?.weekday ?? 0),
    starts_at: row?.starts_at ?? '08:00', has_children: row?.has_children ?? false })
  return (
    <FormDialog open title={row ? 'Change the service time' : 'Add a service time'} submit="Save" onClose={onClose}
      onSubmit={async () => {
        const body = { name: v.name, weekday: Number(v.weekday), starts_at: v.starts_at, has_children: v.has_children }
        if (row) await patch(`/api/service-times/${row.id}`, body)
        else await post('/api/service-times', { ...body, unit_id: v.unit_id })
        await onSaved()
      }}>
      {!row && (
        <Field label="Assembly" required>
          <Select value={v.unit_id} onChange={(_, x) => setV({ ...v, unit_id: x.value })}>
            <option value="">Choose…</option>
            {assemblies.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
          </Select>
        </Field>
      )}
      <Field label="Name" required hint="First service, Second service, Midweek service…"><Input value={v.name} onChange={(_, x) => setV({ ...v, name: x.value })} /></Field>
      <Field label="Day" required>
        <Select value={v.weekday} onChange={(_, x) => setV({ ...v, weekday: x.value })}>{DAYS.map((d, i) => <option key={d} value={i}>{d}</option>)}</Select>
      </Field>
      <Field label="Starts at" required><Input type="time" value={v.starts_at} onChange={(_, x) => setV({ ...v, starts_at: x.value })} /></Field>
      <Checkbox label="Children's check-in at this service" checked={v.has_children} onChange={(_, x) => setV({ ...v, has_children: !!x.checked })} />
    </FormDialog>
  )
}

function RoomDialog({ row, assemblies, onClose, onSaved }: { row: Room | null; assemblies: Today['assemblies']; onClose: () => void; onSaved: () => Promise<void> }) {
  const s = (n: number | null | undefined) => (n === null || n === undefined ? '' : String(n))
  const [v, setV] = useState({ unit_id: row?.unit.id ?? (assemblies.length === 1 ? assemblies[0].id : ''), name: row?.name ?? '', min_age: s(row?.min_age),
    max_age: s(row?.max_age), capacity: s(row?.capacity) })
  const n = (x: string) => (x.trim() === '' ? null : Number(x))
  return (
    <FormDialog open title={row ? 'Change the room' : 'Add a children\'s room'} submit="Save" onClose={onClose}
      onSubmit={async () => {
        const body = { name: v.name, min_age: n(v.min_age), max_age: n(v.max_age), capacity: n(v.capacity) }
        if (row) await patch(`/api/child-rooms/${row.id}`, body)
        else await post('/api/child-rooms', { ...body, unit_id: v.unit_id })
        await onSaved()
      }}>
      {!row && (
        <Field label="Assembly" required>
          <Select value={v.unit_id} onChange={(_, x) => setV({ ...v, unit_id: x.value })}>
            <option value="">Choose…</option>
            {assemblies.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
          </Select>
        </Field>
      )}
      <Field label="Name" required hint="Nursery, Toddlers, Juniors…"><Input value={v.name} onChange={(_, x) => setV({ ...v, name: x.value })} /></Field>
      <Field label="Youngest age" hint="Years. The desk suggests the room that fits a child's age."><Input type="number" min={0} max={18} value={v.min_age} onChange={(_, x) => setV({ ...v, min_age: x.value })} /></Field>
      <Field label="Oldest age"><Input type="number" min={0} max={18} value={v.max_age} onChange={(_, x) => setV({ ...v, max_age: x.value })} /></Field>
      <Field label="How many it holds" hint="Empty: no limit. The desk refuses more."><Input type="number" min={1} value={v.capacity} onChange={(_, x) => setV({ ...v, capacity: x.value })} /></Field>
    </FormDialog>
  )
}
