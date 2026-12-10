import { Badge, Button, Checkbox, Field, Radio, RadioGroup, Select, Tab, TabList } from '@fluentui/react-components'
import { DataTable, Pager, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useState } from 'react'
import { get, post, put } from '../../api'
import { ErrorBar, ListBar, Loading, PageHeader, useUi } from '../../components/ui'
import type { Named } from '../messages/types'

type Settings = { receipt_sms: boolean; receipt_email: boolean; sms_ready: boolean; can_change: boolean; can_send: boolean; places: Named[] }
type Row = { id: string; at: string; kind: string; kind_label: string; what: string; to: string | null; channel: string; address: string; status: string
  status_label: string; note: string | null; by: string; can_retry: boolean }

const when = (iso: string) => new Date(iso).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
const colour: Record<string, 'success' | 'warning' | 'informative'> = { sent: 'success', failed: 'warning', queued: 'informative', sending: 'informative' }
const skipLabel: Record<string, string> = { no_address: 'no number or address', refused: 'said no to messages', opted_out: 'on the stop list', same_address: 'shares a number or address' }

/** Receipts and statements by SMS or e-mail: sending them by themselves, the year's statements, and what was sent. */
export function ReceiptsPage() {
  const ui = useUi()
  const [tick, setTick] = useState(0)
  const { data: s, error: sError } = useLoad(() => get<Settings>('/api/receipt-settings'), [])
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)
  const [per, setPer] = useState(50)
  const [failed, setFailed] = useState<unknown>(null)
  const params = new URLSearchParams({ page: String(page), per_page: String(per), ...(status ? { status } : {}) })
  const { data, loading, error } = useLoad(() => get<{ rows: Row[]; total: number }>(`/api/receipts?${params}`), [params.toString(), tick])
  if (sError) return <div className={ui.page}><ErrorBar error={sError} /></div>
  if (!s) return <Loading />
  const columns: Column<Row>[] = [
    { key: 'at', label: 'When', render: (r) => when(r.at) },
    { key: 'what', label: 'What', render: (r) => <>{r.kind_label}<div className={ui.muted}>{r.what}</div></> },
    { key: 'to', label: 'To', render: (r) => <>{r.to}<div className={ui.muted}>{r.channel} · {r.address}</div></> },
    { key: 'state', label: 'State', render: (r) => <><Badge appearance="tint" color={colour[r.status] ?? 'informative'}>{r.status_label}</Badge>
      {r.note && <div className={ui.muted}>{r.note}</div>}</> },
    { key: 'by', label: 'Asked by', render: (r) => r.by },
    { key: 'act', label: '', render: (r) => r.can_retry
      ? <Button size="small" onClick={() => { setFailed(null); post(`/api/receipts/${r.id}/again`).then(() => setTick((x) => x + 1)).catch(setFailed) }}>Try again</Button> : null },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Receipts and statements" intro="Receipts and giving statements sent by SMS or e-mail. SMS goes through the church's SMS provider and uses its credit." />
      <ErrorBar error={failed} />
      <AutoSend s={s} />
      {s.can_send && <Statements s={s} onSent={() => setTick((x) => x + 1)} />}
      <TabList selectedValue={status} onTabSelect={(_, d) => { setStatus(String(d.value)); setPage(1) }}>
        <Tab value="">All</Tab><Tab value="queued">Waiting</Tab><Tab value="sent">Sent</Tab><Tab value="failed">Not sent</Tab>
      </TabList>
      <ListBar name="receipts-sent" total={data?.total ?? null} exportList="receipts" exportQuery={params.toString()} />
      <ErrorBar error={error} />
      <div className={ui.card}>
        <DataTable label="Receipts and statements sent" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={760} empty="Nothing sent yet." />
        {data && data.total > 0 && <Pager page={page} per={per} total={data.total} options={[25, 50, 100]} onPage={setPage} onPer={(n) => { setPer(n); setPage(1) }} />}
      </div>
    </div>
  )
}

function AutoSend({ s }: { s: Settings }) {
  const ui = useUi()
  const [sms, setSms] = useState(s.receipt_sms)
  const [email, setEmail] = useState(s.receipt_email)
  const [failed, setFailed] = useState<unknown>(null)
  const [saved, setSaved] = useState(false)
  return (
    <div className={ui.card} style={{ maxWidth: '44rem' }}>
      <strong>Send receipts by themselves</strong>
      <p className={ui.muted} style={{ marginTop: 4 }}>Each gift from someone named, and each ticket paid, gets its receipt as soon as it is recorded, to the number or
        address on record (or given when paying online). Members who said no to messages get none.</p>
      <ErrorBar error={failed} />
      <Checkbox label="By SMS" checked={sms} disabled={!s.can_change || (!s.sms_ready && !sms)} onChange={(_, x) => setSms(!!x.checked)} />
      <Checkbox label="By e-mail" checked={email} disabled={!s.can_change} onChange={(_, x) => setEmail(!!x.checked)} />
      {!s.sms_ready && <p className={ui.muted} style={{ margin: 0 }}>For SMS, set up an SMS provider first (Messages → Message settings).</p>}
      {s.can_change
        ? <div className={ui.row}><Button appearance="primary" onClick={() => {
          setFailed(null); setSaved(false)
          put('/api/receipt-settings', { receipt_sms: sms, receipt_email: email }).then(() => setSaved(true)).catch(setFailed)
        }}>Save</Button>{saved && <span role="status">Saved.</span>}</div>
        : <p className={ui.muted} style={{ margin: 0 }}>Those who keep the accounts church-wide change this.</p>}
    </div>
  )
}

function Statements({ s, onSent }: { s: Settings; onSent: () => void }) {
  const ui = useUi()
  const now = new Date().getFullYear()
  const [year, setYear] = useState(now - (new Date().getMonth() < 3 ? 1 : 0))
  const [channel, setChannel] = useState<'sms' | 'email'>('email')
  const [unit, setUnit] = useState('')
  const [busy, setBusy] = useState(false)
  const [failed, setFailed] = useState<unknown>(null)
  const [result, setResult] = useState<{ queued: number; skipped: Record<string, number> } | null>(null)
  const send = () => {
    setBusy(true); setFailed(null); setResult(null)
    post<{ queued: number; skipped: Record<string, number> }>('/api/statements/send', { year, channel, unit_id: unit || null })
      .then((r) => { setResult(r); onSent() }).catch(setFailed).finally(() => setBusy(false))
  }
  const skipped = result ? Object.entries(result.skipped) : []
  return (
    <div className={ui.card} style={{ maxWidth: '44rem' }}>
      <strong>Send the year's giving statements</strong>
      <p className={ui.muted} style={{ marginTop: 4 }}>Every member who gave in the year gets their total, by fund. By e-mail, each gift is listed too.</p>
      <ErrorBar error={failed} />
      <div className={ui.row}>
        <Field label="Year"><Select value={String(year)} onChange={(_, x) => setYear(Number(x.value))}>
          {[now, now - 1, now - 2].map((y) => <option key={y} value={y}>{y}</option>)}
        </Select></Field>
        <Field label="Members of"><Select value={unit} onChange={(_, x) => setUnit(x.value)}>
          <option value="">Every place I record giving for</option>{s.places.map((p) => <option key={p.id} value={p.id}>{p.name} and those under it</option>)}
        </Select></Field>
        <Field label="Send by"><RadioGroup layout="horizontal" value={channel} onChange={(_, d) => setChannel(d.value as 'sms' | 'email')}>
          <Radio value="email" label="E-mail" /><Radio value="sms" label="SMS" disabled={!s.sms_ready} />
        </RadioGroup></Field>
      </div>
      <div className={ui.row}><Button appearance="primary" disabled={busy} onClick={send}>Send statements</Button></div>
      {result && <p role="status" style={{ marginBottom: 0 }}>{result.queued} statement{result.queued === 1 ? '' : 's'} on the way.
        {skipped.length > 0 && ` Not sent: ${skipped.map(([k, n]) => `${n} ${skipLabel[k] ?? k}`).join(', ')}.`}</p>}
    </div>
  )
}
