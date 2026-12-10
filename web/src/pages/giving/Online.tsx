import { Badge, Button, Checkbox, Field, Input, Select, Tab, TabList } from '@fluentui/react-components'
import { DataTable, Pager, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useEffect, useState } from 'react'
import { get, post, put } from '../../api'
import { ErrorBar, ListBar, Loading, PageHeader, useUi } from '../../components/ui'
import { useQuery } from '../../router'
import { money } from '../events/Events'

type Row = { id: string; at: string; purpose: 'gift' | 'event'; what: string; unit: string | null; name: string; amount_minor: number; currency: string; provider: string
  reference: string; provider_ref: string | null; channel: string | null; status: string; status_label: string; status_note: string | null; receipt_no: string | null }

const when = (iso: string) => new Date(iso).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
const colour: Record<string, 'success' | 'warning' | 'danger' | 'informative'> = { paid: 'success', pending: 'informative', mismatch: 'danger', failed: 'warning', expired: 'warning' }

/** Gifts and tickets paid online, as the provider reported them. A paid gift is already in Gifts with its receipt. */
export function OnlinePaymentsPage() {
  const ui = useUi()
  const query = useQuery()
  const [status, setStatus] = useState(query.get('status') ?? '')
  const [page, setPage] = useState(1)
  const [per, setPer] = useState(50)
  const [tick, setTick] = useState(0)
  const [failed, setFailed] = useState<unknown>(null)
  useEffect(() => { const s = query.get('status'); if (s) setStatus(s) }, [query])
  const params = new URLSearchParams({ page: String(page), per_page: String(per), ...(status ? { status } : {}) })
  const { data, loading, error } = useLoad(() => get<{ rows: Row[]; total: number }>(`/api/online-payments?${params}`), [params.toString(), tick])
  const columns: Column<Row>[] = [
    { key: 'at', label: 'When', render: (r) => when(r.at) },
    { key: 'what', label: 'For', render: (r) => <>{r.what}{r.unit && <div className={ui.muted}>{r.unit}</div>}</> },
    { key: 'who', label: 'From', render: (r) => r.name },
    { key: 'amount', label: 'Amount', render: (r) => money(r.amount_minor, r.currency) },
    { key: 'status', label: 'State', render: (r) => (
      <><Badge appearance="tint" color={colour[r.status] ?? 'informative'}>{r.status_label}</Badge>
        {r.receipt_no && <div className={ui.muted}>Receipt {r.receipt_no}</div>}
        {r.status_note && <div className={ui.muted}>{r.status_note}</div>}</>) },
    { key: 'ref', label: 'Reference', render: (r) => <>{r.reference}<div className={ui.muted}>{[r.provider, r.provider_ref, r.channel].filter(Boolean).join(' · ')}</div></> },
    { key: 'act', label: '', render: (r) => (r.status === 'pending'
      ? <Button size="small" onClick={() => { setFailed(null); post(`/api/online-payments/${r.id}/check`).then(() => setTick((x) => x + 1)).catch(setFailed) }}>Ask again</Button>
      : null) },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Online payments" intro="Gifts and tickets paid on the giving page or a pay link. Each is recorded only after the provider confirms it." />
      <ErrorBar error={error ?? failed} />
      <TabList selectedValue={status} onTabSelect={(_, d) => { setStatus(String(d.value)); setPage(1) }}>
        <Tab value="">All</Tab><Tab value="paid">Paid</Tab><Tab value="pending">Waiting</Tab><Tab value="mismatch">Amount differs</Tab><Tab value="failed">Not paid</Tab>
      </TabList>
      <ListBar name="online-payments" total={data?.total ?? null} exportList="onlinepayments" exportQuery={params.toString()} />
      <div className={ui.card}>
        <DataTable label="Online payments" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={760} empty="No online payments here." />
        {data && data.total > 0 && <Pager page={page} per={per} total={data.total} options={[25, 50, 100]} onPage={setPage} onPer={(n) => { setPer(n); setPage(1) }} />}
      </div>
    </div>
  )
}

type Settings = { provider: string | null; giving_open: boolean; events_open: boolean; ready: boolean; providers: Record<string, string>
  keys: Record<string, Record<string, string>>; saved: Record<string, boolean>; plain: Record<string, string>; giving_page: string; notice_url: string; https: boolean }

const help: Record<string, string> = {
  hubtel: 'From your Hubtel account: the API ID and key (Developers → API keys) and the merchant account number. Hubtel answers only servers whose address is on the account\'s allow-list: ask Hubtel to add this server.',
  paystack: 'From your Paystack dashboard: Settings → API keys & webhooks. Put the notice address below in "Webhook URL". Use the test key first, then the live key.',
  flutterwave: 'From your Flutterwave dashboard: Settings → API keys, and Settings → Webhooks (choose a secret hash; put the same one here). Put the notice address below in "Webhook URL".',
  custom: 'For a payment gateway the church runs itself or had built. It must follow the Zoe payment gateway contract (ask your installer for it): an address that starts a payment, an address that tells its state, an access token, and signed notices.',
}

/** The provider and its keys (never shown back), and whether the giving page and event pay links are open. */
export function PaymentSettingsPage() {
  const ui = useUi()
  const [tick, setTick] = useState(0)
  const { data: s, error } = useLoad(() => get<Settings>('/api/payment-settings'), [tick])
  const [d, setD] = useState<{ provider: string; keys: Record<string, string>; giving_open: boolean; events_open: boolean } | null>(null)
  const [failed, setFailed] = useState<unknown>(null)
  const [saved, setSaved] = useState(false)
  useEffect(() => { if (s) setD({ provider: s.provider ?? '', keys: { ...s.plain }, giving_open: s.giving_open, events_open: s.events_open }) }, [s])
  if (error) return <div className={ui.page}><ErrorBar error={error} /></div>
  if (!s || !d) return <Loading />
  const keys = s.keys[d.provider] ?? {}
  const save = () => {
    setFailed(null)
    setSaved(false)
    put('/api/payment-settings', { provider: d.provider || null, keys: d.keys, giving_open: d.giving_open, events_open: d.events_open })
      .then(() => { setSaved(true); setTick((x) => x + 1) }).catch(setFailed)
  }
  return (
    <div className={ui.page}>
      <PageHeader title="Online payment settings" intro="Let people give, and pay for event tickets, by mobile money or card through the church's payment provider." />
      <ErrorBar error={failed} />
      {saved && <p role="status" className={ui.card}>Saved.</p>}
      {!s.https && <p className={ui.card}>This server is not reached over https. Providers send people back, and send their notices, only to an https address: set that up before going live.</p>}
      <div className={ui.card} style={{ maxWidth: '44rem' }}>
        <Field label="Payment provider">
          <Select value={d.provider} onChange={(_, x) => setD({ ...d, provider: x.value, keys: {} })}>
            <option value="">None</option>{Object.entries(s.providers).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
          </Select>
        </Field>
        {d.provider && <p className={ui.muted}>{help[d.provider]}</p>}
        {Object.entries(keys).map(([k, label]) => (
          <Field key={k} label={label} hint={d.provider === s.provider && s.saved[k] && !(k in s.plain) ? 'Saved. Leave empty to keep it.' : undefined}>
            <Input value={d.keys[k] ?? ''} type={k in s.plain || k.endsWith('_url') || k === 'merchant_account' || k === 'api_id' ? 'text' : 'password'} autoComplete="off"
              onChange={(_, x) => setD({ ...d, keys: { ...d.keys, [k]: x.value } })} />
          </Field>
        ))}
        {d.provider && <>
          <Checkbox label="Open the giving page" checked={d.giving_open} onChange={(_, x) => setD({ ...d, giving_open: !!x.checked })} />
          <Checkbox label="Allow pay links for event tickets" checked={d.events_open} onChange={(_, x) => setD({ ...d, events_open: !!x.checked })} />
        </>}
        <div className={ui.row}><Button appearance="primary" onClick={save}>Save</Button></div>
      </div>
      <div className={ui.card} style={{ maxWidth: '44rem' }}>
        <p><strong>The giving page:</strong> <a href={s.giving_page} target="_blank" rel="noreferrer">{s.giving_page}</a>. Share it, or print it as a QR code for the notice board.</p>
        <p><strong>Notice address</strong> (the provider's webhook): <code>{s.notice_url}</code></p>
        <p className={ui.muted}>Every payment is checked with the provider before it is recorded, so a notice that goes astray only delays it a few minutes.</p>
      </div>
    </div>
  )
}
