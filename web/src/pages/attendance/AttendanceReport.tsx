import { Field, Input, Select } from '@fluentui/react-components'
import { Card, DataTable, ExportMenu, Figures, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useState } from 'react'
import { get } from '../../api'
import { ErrorBar, PageHeader, useUi } from '../../components/ui'
import { go } from '../../router'
import type { ServiceRow } from '../../types'
import { when } from './ServicePicker'

type Absent = { id: string; name: string; reference: string; phone: string | null; unit: string; stage: string; last_seen: string }
const iso = (d: Date) => d.toISOString().slice(0, 10)

/** Attendance over a period, and the people not seen for some weeks (someone to call). */
export function AttendanceReportPage() {
  const ui = useUi()
  const [from, setFrom] = useState(iso(new Date(Date.now() - 27 * 86400000)))
  const [to, setTo] = useState(iso(new Date()))
  const [weeks, setWeeks] = useState('3')
  const range = new URLSearchParams({ from, to, all: '1' })
  const services = useLoad(() => get<{ rows: ServiceRow[]; total: number }>(`/api/services?${range}`), [range.toString()])
  const absent = useLoad(() => get<{ rows: Absent[] }>(`/api/attendance/absent?weeks=${weeks}`), [weeks])
  const rows = services.data?.rows ?? []
  const sum = (k: 'checked_in' | 'first_timers' | 'children') => rows.reduce((n, s) => n + s[k], 0)
  const counted = rows.filter((s) => s.headcount !== null)

  const serviceColumns: Column<ServiceRow>[] = [
    { key: 'when', label: 'When', render: (s) => when(s) },
    { key: 'name', label: 'Service', render: (s) => s.name },
    { key: 'unit', label: 'Assembly', render: (s) => s.unit.name },
    { key: 'in', label: 'Checked in', end: true, render: (s) => s.checked_in },
    { key: 'first', label: 'First-timers', end: true, render: (s) => s.first_timers },
    { key: 'kids', label: 'Children', end: true, render: (s) => (s.has_children ? s.children : '') },
    { key: 'head', label: 'Headcount', end: true, render: (s) => s.headcount ?? '' },
  ]
  const absentColumns: Column<Absent>[] = [
    { key: 'ref', label: 'No.', width: 90, render: (m) => m.reference },
    { key: 'name', label: 'Name', render: (m) => <><strong>{m.name}</strong>{m.phone && <div className={ui.muted}>{m.phone}</div>}</> },
    { key: 'unit', label: 'Assembly', render: (m) => m.unit },
    { key: 'stage', label: 'Stage', render: (m) => m.stage },
    { key: 'seen', label: 'Last seen', render: (m) => new Date(`${m.last_seen}T00:00`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) },
  ]

  return (
    <div className={ui.page}>
      <PageHeader title="Attendance report" intro="How many came, and who has not been seen for a while. Open a person to give them a follow-up." />
      <ErrorBar error={services.error || absent.error} />
      <Card title="Services in a period" actions={<ExportMenu url="/api/export/services" name="attendance" query={range.toString()} total={services.data?.total ?? null} formats={['xlsx', 'csv']} />}>
        <div className={ui.row}>
          <Field label="From"><Input type="date" value={from} onChange={(_, x) => setFrom(x.value)} /></Field>
          <Field label="To"><Input type="date" value={to} onChange={(_, x) => setTo(x.value)} /></Field>
        </div>
        <Figures items={[
          { label: 'Services', value: rows.length }, { label: 'Checked in', value: sum('checked_in') },
          { label: 'Average checked in', value: rows.length ? Math.round(sum('checked_in') / rows.length) : '–' },
          { label: 'First-timers', value: sum('first_timers') }, { label: 'Children', value: sum('children') },
          { label: 'Average headcount', value: counted.length ? Math.round(counted.reduce((n, s) => n + (s.headcount ?? 0), 0) / counted.length) : '–' },
        ]} />
        <DataTable label="Services in the period" columns={serviceColumns} rows={rows} loading={services.loading} minWidth={720}
          empty="No services in this period." onOpen={(s) => go(`/services/${s.id}`)} />
      </Card>
      <Card title="Not seen lately" actions={<ExportMenu url="/api/export/absent" name="not-seen" query={`weeks=${weeks}`} total={absent.data?.rows.length ?? null} formats={['xlsx', 'csv']} />}>
        <Field label="Not checked in for">
          <Select value={weeks} onChange={(_, x) => setWeeks(x.value)} style={{ width: 200 }}>
            {['2', '3', '4', '6', '8', '12'].map((w) => <option key={w} value={w}>{w} weeks</option>)}
          </Select>
        </Field>
        <p className={ui.muted}>People who came before, at assemblies that record attendance, and have not been checked in since.</p>
        <DataTable label="Not seen lately" columns={absentColumns} rows={absent.data?.rows ?? []} loading={absent.loading} minWidth={640}
          empty="Everyone who comes has been seen in that time." onOpen={(m) => go(`/members/${m.id}`)} />
      </Card>
    </div>
  )
}
