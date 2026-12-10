import { Badge, Button, Field, Input, Select } from '@fluentui/react-components'
import { AddRegular } from '@fluentui/react-icons'
import { DataTable, FilterPanel, Pager, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useEffect, useState } from 'react'
import { get, post } from '../../api'
import { ErrorBar, ListBar, PageHeader, useUi } from '../../components/ui'
import { clearQuery, go, useQuery } from '../../router'
import { useSession } from '../../session'
import type { ServiceRow, Today } from '../../types'
import { OneOff, when } from './ServicePicker'

type Filters = { from: string; to: string; status: string; unit_id: string }
const none: Filters = { from: '', to: '', status: '', unit_id: '' }

/** Every service with its figures: named check-ins, first-timers, children and the ushers' headcount. */
export function ServicesPage() {
  const ui = useUi()
  const { can } = useSession()
  const query = useQuery()
  const [f, setF] = useState<Filters>({ ...none, from: query.get('from') ?? '', status: query.get('status') ?? '' })
  const [draft, setDraft] = useState<Filters>(f)
  const [page, setPage] = useState(1)
  const [per, setPer] = useState(50)
  const [today, setToday] = useState<Today | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [starting, setStarting] = useState(false)
  const record = can('attendance.record')
  useEffect(() => { if (record) void get<Today>('/api/services/today').then(setToday).catch(() => setToday(null)) }, [record])
  useEffect(() => { if (query.get('new') && record) { setStarting(true); clearQuery() } }, [query, record])

  const params = new URLSearchParams(Object.entries(f).filter(([, v]) => v !== ''))
  const { data, loading, error: loadError } = useLoad(() => get<{ rows: ServiceRow[]; total: number }>(`/api/services?${params}&page=${page}&per_page=${per}`),
    [params.toString(), page, per])
  const count = Object.values(f).filter((v) => v !== '').length
  const columns: Column<ServiceRow>[] = [
    { key: 'when', label: 'When', render: (s) => when(s) },
    { key: 'name', label: 'Service', render: (s) => <><strong>{s.name}</strong>{s.status === 'open' && <> <Badge appearance="tint" color="warning">Open</Badge></>}</> },
    { key: 'unit', label: 'Assembly', render: (s) => s.unit.name },
    { key: 'in', label: 'Checked in', end: true, render: (s) => s.checked_in },
    { key: 'first', label: 'First-timers', end: true, render: (s) => s.first_timers },
    { key: 'kids', label: 'Children', end: true, render: (s) => (s.has_children ? s.children : '') },
    { key: 'head', label: 'Headcount', end: true, render: (s) => s.headcount ?? '' },
  ]

  return (
    <div className={ui.page}>
      <PageHeader title="Services" intro="Who was at each service: people checked in by card or by name, children in their rooms, and the ushers' headcount."
        actions={record && <Button appearance="primary" icon={<AddRegular />} onClick={() => setStarting(true)}>Start a service</Button>} />
      <ErrorBar error={loadError || error} />
      <ListBar exportList="services" exportQuery={params.toString()} name="services" total={data?.total ?? null}>
        <FilterPanel count={count} onOpen={() => setDraft(f)} onClear={() => { setF(none); setDraft(none); setPage(1) }} onApply={() => { setF(draft); setPage(1) }}>
          <Field label="From"><Input type="date" value={draft.from} onChange={(_, x) => setDraft({ ...draft, from: x.value })} /></Field>
          <Field label="To"><Input type="date" value={draft.to} onChange={(_, x) => setDraft({ ...draft, to: x.value })} /></Field>
          <Field label="Status">
            <Select value={draft.status} onChange={(_, x) => setDraft({ ...draft, status: x.value })}>
              <option value="">Open or closed</option><option value="open">Open</option><option value="closed">Closed</option>
            </Select>
          </Field>
        </FilterPanel>
      </ListBar>
      <div className={ui.card}>
        <DataTable label="Services" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={720}
          empty={count ? 'No service matches the filters.' : 'No services yet. Start one from Check-in, or here.'} onOpen={(s) => go(`/services/${s.id}`)} />
        {data && data.total > 0 && <Pager page={page} per={per} total={data.total} options={[25, 50, 100, 200]} onPage={setPage} onPer={(n) => { setPer(n); setPage(1) }} />}
      </div>
      {starting && today && <OneOff assemblies={today.assemblies} children={false} onClose={() => setStarting(false)}
        onStart={async (b) => { try { go(`/services/${(await post<{ id: string }>('/api/services', b)).id}`) } catch (e) { setError(e); throw e } }} />}
    </div>
  )
}
