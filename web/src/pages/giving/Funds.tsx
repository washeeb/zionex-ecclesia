import { Badge, Button, Checkbox, Field, Input, Select } from '@fluentui/react-components'
import { AddRegular, PrintRegular } from '@fluentui/react-icons'
import { DataTable, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useState } from 'react'
import { get, patch, post } from '../../api'
import { printSheet } from '../../components/sheet'
import { ErrorBar, FormDialog, Loading, PageHeader, useUi } from '../../components/ui'
import { money } from '../events/Events'
import { useGivingOptions } from './Gifts'
import type { Fund, GivingOptions } from './types'

/** The funds gifts go to. Closed, never deleted: past gifts keep their fund. */
export function FundsPage() {
  const ui = useUi()
  const [tick, setTick] = useState(0)
  const { data: o, error } = useLoad(() => get<GivingOptions>('/api/giving/options'), [tick])
  const [open, setOpen] = useState<Fund | 'new' | null>(null)
  const [failed, setFailed] = useState<unknown>(null)
  if (error) return <div className={ui.page}><ErrorBar error={error} /></div>
  if (!o) return <Loading />
  const columns: Column<Fund>[] = [
    { key: 'name', label: 'Fund', render: (f) => (
      <>{o.can_keep_funds ? <Button appearance="transparent" style={{ padding: 0, minWidth: 0 }} onClick={() => setOpen(f)}>{f.name}</Button> : f.name}
        {!f.is_active && <> <Badge appearance="tint">Closed</Badge></>}</>) },
    { key: 'kind', label: 'Kind', render: (f) => o.kinds[f.kind] ?? f.kind },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Funds" intro="What gifts are for: tithe, offering, seeds, projects. A fund no longer used is closed; past gifts keep it."
        actions={o.can_keep_funds && <div className={ui.row}>
          {o.funds.length === 0 && <Button onClick={() => { setFailed(null); post('/api/giving-funds/usual').then(() => setTick((x) => x + 1)).catch(setFailed) }}>Add the usual funds</Button>}
          <Button appearance="primary" icon={<AddRegular />} onClick={() => setOpen('new')}>Add a fund</Button>
        </div>} />
      <ErrorBar error={failed} />
      <div className={ui.card}><DataTable label="Funds" columns={columns} rows={o.funds} minWidth={420} empty="No funds yet." /></div>
      {open && <FundDialog fund={open === 'new' ? null : open} kinds={o.kinds} onClose={() => setOpen(null)} onSaved={() => setTick((x) => x + 1)} />}
    </div>
  )
}

function FundDialog({ fund, kinds, onClose, onSaved }: { fund: Fund | null; kinds: Record<string, string>; onClose: () => void; onSaved: () => void }) {
  const [d, setD] = useState({ name: fund?.name ?? '', kind: fund?.kind ?? 'offering', is_active: fund?.is_active ?? true })
  return (
    <FormDialog open title={fund ? fund.name : 'Add a fund'} submit="Save" onClose={onClose}
      onSubmit={async () => { if (fund) await patch(`/api/giving-funds/${fund.id}`, d); else await post('/api/giving-funds', d); onSaved() }}>
      <Field label="Name" required><Input value={d.name} onChange={(_, x) => setD({ ...d, name: x.value })} maxLength={80} /></Field>
      <Field label="Kind"><Select value={d.kind} onChange={(_, x) => setD({ ...d, kind: x.value })}>{Object.entries(kinds).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select></Field>
      {fund && <Checkbox label="Open for new gifts" checked={d.is_active} onChange={(_, x) => setD({ ...d, is_active: !!x.checked })} />}
    </FormDialog>
  )
}

type Total = { fund: string; month: string; amount_minor: number }

/** Totals per fund and month, at the places the person sees or under one of them; printable. */
export function TotalsPage() {
  const ui = useUi()
  const { data: o } = useGivingOptions()
  const now = new Date()
  const [from, setFrom] = useState(`${now.getFullYear()}-01-01`)
  const [to, setTo] = useState(now.toISOString().slice(0, 10))
  const [unit, setUnit] = useState('')
  const [data, setData] = useState<{ rows: Total[]; currency: string } | null>(null)
  const [error, setError] = useState<unknown>(null)
  const load = () => {
    setError(null)
    get<{ rows: Total[]; currency: string }>(`/api/giving/totals?from=${from}&to=${to}${unit ? `&unit_id=${unit}` : ''}`).then(setData).catch(setError)
  }
  const months = [...new Set((data?.rows ?? []).map((r) => r.month))].sort()
  const funds = [...new Set((data?.rows ?? []).map((r) => r.fund))].sort()
  const cell = (f: string, m: string) => data?.rows.find((r) => r.fund === f && r.month === m)?.amount_minor ?? 0
  const label = (m: string) => new Date(`${m}-15T12:00:00`).toLocaleDateString('en-GB', { month: 'short', year: 'numeric' })
  const cur = data?.currency ?? o?.currency ?? ''
  const table = funds.map((f) => [f, ...months.map((m) => money(cell(f, m), cur)), money(months.reduce((s, m) => s + cell(f, m), 0), cur)])
  const totalRow = ['Total', ...months.map((m) => money(funds.reduce((s, f) => s + cell(f, m), 0), cur)), money((data?.rows ?? []).reduce((s, r) => s + r.amount_minor, 0), cur)]
  return (
    <div className={ui.page}>
      <PageHeader title="Giving totals" intro="How much came in for each fund, month by month."
        actions={data && funds.length > 0 && <Button icon={<PrintRegular />}
          onClick={() => printSheet('Giving totals', [`${from} to ${to}${unit ? ` · ${o?.see_at.find((p) => p.id === unit)?.name ?? ''}` : ''}`], ['Fund', ...months.map(label), 'Total'], [...table, totalRow])}>Print</Button>} />
      <div className={ui.row} style={{ alignItems: 'end' }}>
        <Field label="From"><Input type="date" value={from} onChange={(_, x) => setFrom(x.value)} /></Field>
        <Field label="To"><Input type="date" value={to} onChange={(_, x) => setTo(x.value)} /></Field>
        {o && o.see_at.length > 1 && (
          <Field label="Place"><Select value={unit} onChange={(_, x) => setUnit(x.value)}>
            <option value="">All my places</option>{o.see_at.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </Select></Field>
        )}
        <Button appearance="primary" onClick={load}>Show</Button>
      </div>
      <ErrorBar error={error} />
      {data && (
        <div className={ui.card} style={{ overflowX: 'auto' }}>
          {funds.length === 0 ? <p className={ui.muted}>No giving in that time.</p> : (
            <table style={{ borderCollapse: 'collapse', width: '100%' }}>
              <thead><tr>{['Fund', ...months.map(label), 'Total'].map((h) => <th key={h} style={{ textAlign: 'left', padding: '6px 8px' }}>{h}</th>)}</tr></thead>
              <tbody>{[...table, totalRow].map((r, i) => (
                <tr key={r[0]} style={i === table.length ? { fontWeight: 600 } : undefined}>{r.map((c, j) => <td key={j} style={{ padding: '6px 8px', whiteSpace: 'nowrap' }}>{c}</td>)}</tr>
              ))}</tbody>
            </table>
          )}
        </div>
      )}
    </div>
  )
}
