import { Badge, Button, Checkbox, Field, Input, Select } from '@fluentui/react-components'
import { AddRegular } from '@fluentui/react-icons'
import { DataTable, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useEffect, useState } from 'react'
import { get, post } from '../../api'
import { ErrorBar, FormDialog, PageHeader, useUi } from '../../components/ui'
import { go } from '../../router'
import type { RotaRow } from '../../types'
import { longDay } from './ServicePlans'

const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday']

/** The rotas at the person's assemblies: ushers, sound desk, worship team… and who serves next. */
export function RotasPage() {
  const ui = useUi()
  const [closed, setClosed] = useState(false)
  const [adding, setAdding] = useState(false)
  const { data, loading, error } = useLoad(() => get<{ rows: RotaRow[]; can_add: boolean }>(`/api/rotas${closed ? '?closed=1' : ''}`), [closed])
  const columns: Column<RotaRow>[] = [
    { key: 'name', label: 'Rota', render: (r) => <a href={`/app/rotas/${r.id}`} onClick={(e) => { e.preventDefault(); go(`/rotas/${r.id}`) }}>{r.name}</a> },
    { key: 'unit', label: 'Assembly', render: (r) => r.unit.name },
    { key: 'dept', label: 'Department', render: (r) => r.department?.name ?? '' },
    { key: 'when', label: 'When', render: (r) => (r.weekday != null ? `${DAYS[r.weekday]}s, ${r.per_day} ${r.per_day === 1 ? 'person' : 'people'}` : `${r.per_day} a time`) },
    { key: 'team', label: 'Team', render: (r) => r.team ?? 0 },
    { key: 'next', label: 'Next', render: (r) => (r.next_on ? <>{longDay(r.next_on)}: {r.next?.join(', ')}</> : <Badge appearance="tint" color="warning">Nobody down yet</Badge>) },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Rotas" intro="Who serves when: ushers, sound desk, worship team, children's church… Each rota has its team and its days."
        actions={data?.can_add && <Button appearance="primary" icon={<AddRegular />} onClick={() => setAdding(true)}>Add a rota</Button>} />
      <ErrorBar error={error} />
      <Checkbox label="Show closed rotas" checked={closed} onChange={(_, x) => setClosed(!!x.checked)} />
      <div className={ui.card}>
        <DataTable label="Rotas" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={760}
          empty={closed ? 'No closed rotas.' : 'No rotas yet.'} />
      </div>
      {adding && <NewRota onClose={() => setAdding(false)} onSaved={(id) => go(`/rotas/${id}`)} />}
    </div>
  )
}

function NewRota({ onClose, onSaved }: { onClose: () => void; onSaved: (id: string) => void }) {
  const [o, setO] = useState<{ assemblies: { id: string; name: string }[]; departments: { id: string; name: string }[] } | null>(null)
  const [d, setD] = useState({ unit_id: '', department_id: '', name: '', weekday: '0', per_day: '2' })
  useEffect(() => { void get<NonNullable<typeof o>>('/api/rotas/options').then((x) => { setO(x); setD((v) => ({ ...v, unit_id: x.assemblies[0]?.id ?? '' })) }) }, [])
  const set = (k: keyof typeof d) => (_: unknown, x: { value: string }) => setD({ ...d, [k]: x.value })
  return (
    <FormDialog open title="Add a rota" submit="Add it" onClose={onClose}
      onSubmit={async () => {
        const r = await post<{ id: string }>('/api/rotas', { unit_id: d.unit_id, department_id: d.department_id || null, name: d.name,
          weekday: d.weekday === '' ? null : Number(d.weekday), per_day: Number(d.per_day) })
        onSaved(r.id)
      }}>
      <Field label="Assembly" required><Select value={d.unit_id} onChange={set('unit_id')}>{o?.assemblies.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}</Select></Field>
      <Field label="Department" hint="A department's head keeps its rotas.">
        <Select value={d.department_id} onChange={set('department_id')}><option value="">None</option>{o?.departments.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}</Select>
      </Field>
      <Field label="Name" required hint="Ushers, Sound desk, Worship team…"><Input value={d.name} onChange={set('name')} maxLength={100} /></Field>
      <Field label="Day"><Select value={d.weekday} onChange={set('weekday')}>{DAYS.map((x, i) => <option key={x} value={String(i)}>{x}s</option>)}<option value="">Any day</option></Select></Field>
      <Field label="People each time" required><Input type="number" min={1} max={50} value={d.per_day} onChange={set('per_day')} /></Field>
    </FormDialog>
  )
}
