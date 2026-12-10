import { Badge, Button, Field, Input, Select, Tab, TabList } from '@fluentui/react-components'
import { AddRegular } from '@fluentui/react-icons'
import { DataTable, Pager, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useEffect, useState } from 'react'
import { get, post } from '../../api'
import { ErrorBar, FormDialog, PageHeader, useUi } from '../../components/ui'
import { clearQuery, go, useQuery } from '../../router'
import type { PlanRow } from '../../types'

export const longDay = (d: string) => new Date(`${d}T00:00:00`).toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })

type Options = { assemblies: { id: string; name: string; times: { id: string; name: string; weekday: number; starts_at: string }[] }[]; weekdays: string[] }

/** Plans for the coming services (or past ones): their theme and order of service. */
export function ServicePlansPage() {
  const ui = useUi()
  const query = useQuery()
  const [tab, setTab] = useState('upcoming')
  const [page, setPage] = useState(1)
  const [per, setPer] = useState(50)
  const [adding, setAdding] = useState(false)
  useEffect(() => { if (query.get('new')) { setAdding(true); clearQuery() } }, [query])
  const { data, loading, error } = useLoad(() => get<{ rows: PlanRow[]; total: number; can_plan: boolean }>(`/api/service-plans?when=${tab}&page=${page}&per_page=${per}`),
    [tab, page, per])
  const columns: Column<PlanRow>[] = [
    { key: 'day', label: 'Day', render: (p) => `${longDay(p.held_on)}${p.starts_at ? `, ${p.starts_at}` : ''}` },
    { key: 'title', label: 'Service', render: (p) => <><a href={`/app/service-plans/${p.id}`} onClick={(e) => { e.preventDefault(); go(`/service-plans/${p.id}`) }}>{p.title}</a>
      {p.status === 'draft' && <> <Badge appearance="tint" color="warning">Draft</Badge></>}</> },
    { key: 'unit', label: 'Assembly', render: (p) => p.unit.name },
    { key: 'theme', label: 'Theme', render: (p) => p.theme ?? '' },
    { key: 'items', label: 'Parts', render: (p) => p.items ?? 0 },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Service plans" intro="The order of service for each coming service: songs, prayers, readings, the sermon, and who leads each part."
        actions={data?.can_plan && <Button appearance="primary" icon={<AddRegular />} onClick={() => setAdding(true)}>Plan a service</Button>} />
      <ErrorBar error={error} />
      <TabList selectedValue={tab} onTabSelect={(_, d) => { setTab(String(d.value)); setPage(1) }}>
        <Tab value="upcoming">Coming up</Tab><Tab value="past">Past</Tab>
      </TabList>
      <div className={ui.card}>
        <DataTable label="Service plans" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={680}
          empty={tab === 'upcoming' ? 'No service planned yet.' : 'No past plans.'} />
        {data && data.total > 0 && <Pager page={page} per={per} total={data.total} options={[25, 50, 100]} onPage={setPage} onPer={(n) => { setPer(n); setPage(1) }} />}
      </div>
      {adding && <NewPlan onClose={() => setAdding(false)} onSaved={(id) => go(`/service-plans/${id}`)} />}
    </div>
  )
}

/** The next date on or after today that falls on the weekday. */
const nextOn = (weekday: number) => {
  const d = new Date()
  d.setDate(d.getDate() + ((weekday - d.getDay() + 7) % 7))
  return d.toLocaleDateString('en-CA')
}

function NewPlan({ onClose, onSaved }: { onClose: () => void; onSaved: (id: string) => void }) {
  const [o, setO] = useState<Options | null>(null)
  const [unit, setUnit] = useState('')
  const [time, setTime] = useState('')
  const [on, setOn] = useState(new Date().toLocaleDateString('en-CA'))
  const [title, setTitle] = useState('')
  const [starts, setStarts] = useState('')
  useEffect(() => {
    void get<Options>('/api/service-plans/options').then((x) => {
      setO(x)
      const a = x.assemblies[0]
      if (a) { setUnit(a.id); if (a.times[0]) { setTime(a.times[0].id); setOn(nextOn(a.times[0].weekday)) } }
    })
  }, [])
  const times = o?.assemblies.find((a) => a.id === unit)?.times ?? []
  const pickTime = (id: string) => { setTime(id); const t = times.find((x) => x.id === id); if (t) setOn(nextOn(t.weekday)) }
  return (
    <FormDialog open title="Plan a service" submit="Plan it" onClose={onClose}
      onSubmit={async () => {
        const r = await post<{ id: string }>('/api/service-plans', { unit_id: unit, held_on: on, ...(time ? { service_time_id: time } : { title, starts_at: starts || null }) })
        onSaved(r.id)
      }}>
      <Field label="Assembly" required>
        <Select value={unit} onChange={(_, x) => { setUnit(x.value); setTime('') }}>{o?.assemblies.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}</Select>
      </Field>
      <Field label="Service">
        <Select value={time} onChange={(_, x) => pickTime(x.value)}>
          {times.map((t) => <option key={t.id} value={t.id}>{t.name} ({o?.weekdays[t.weekday]} {t.starts_at})</option>)}
          <option value="">A one-off service</option>
        </Select>
      </Field>
      <Field label="Day" required><Input type="date" value={on} onChange={(_, x) => setOn(x.value)} /></Field>
      {!time && (
        <>
          <Field label="Name" required hint="Watch-night service, Harvest thanksgiving…"><Input value={title} onChange={(_, x) => setTitle(x.value)} maxLength={100} /></Field>
          <Field label="Starts at"><Input type="time" value={starts} onChange={(_, x) => setStarts(x.value)} /></Field>
        </>
      )}
    </FormDialog>
  )
}
