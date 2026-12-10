import { Badge, Button, Checkbox, Field, Input, Select, Tab, TabList } from '@fluentui/react-components'
import { AddRegular, ArrowSwapRegular, PrintRegular } from '@fluentui/react-icons'
import { DataTable, Pager, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useEffect, useState } from 'react'
import { get, patch, post, put } from '../../api'
import { printSheet } from '../../components/sheet'
import { ErrorBar, FormDialog, ListBar, Loading, PageHeader, ReasonDialog, useUi } from '../../components/ui'
import { clearQuery, useQuery } from '../../router'
import { TowardsProject } from '../projects/Towards'
import { money } from '../events/Events'
import type { Named } from '../messages/types'
import { toMinor } from '../giving/types'

export type Place = Named & { level: string; parent_id: string | null }
export type Account = { id: string; name: string; kind: string; provider: string | null; number_end: string | null; is_active: boolean; unit: Named
  balance_minor: number; can_manage: boolean }
export type Category = { id: string; name: string; kind: 'income' | 'expense'; is_active: boolean }
export type FinanceOptions = {
  currency: string; categories: Category[]; accounts: Account[]; account_kinds: Record<string, string>; methods: Record<string, string>
  kinds: Record<string, string>; see_at: Place[]; manage_at: Place[]; can_keep_rules: boolean
  settings: { approval_over_minor: number; remit_percent: number | null; remit_to: string | null }; remit_to: Record<string, string>
}
export type Entry = { id: string; voucher_no: string | null; on: string; kind: string; account: Named; category: Named | null; unit: Named; amount_minor: number; currency: string
  party: string | null; reference: string | null; note: string | null; status: 'posted' | 'waiting' | 'rejected'; reverses_id: string | null
  by: string | null; decided_by: string | null; reject_reason: string | null; can_reverse?: boolean; can_decide?: boolean
  project?: { id: string; name: string; number: string } | null }
type Remit = { id: string; number: string | null; from: Named; to: Named; period: string; amount_minor: number; currency: string; sent_on: string; method: string
  reference: string | null; note: string | null; status: 'sent' | 'received' | 'withdrawn'; sent_by: string | null; received_by: string | null
  withdraw_reason: string | null; can_receive: boolean; can_withdraw: boolean }

const today = () => new Date().toISOString().slice(0, 10)
const day = (d: string) => new Date(`${d}T12:00:00`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' })
const monthLabel = (p: string) => new Date(`${p}-15T12:00:00`).toLocaleDateString('en-GB', { month: 'long', year: 'numeric' })
const decimal = (minor: number) => (minor / 100).toFixed(2)

export function useFinanceOptions(tick = 0) {
  return useLoad(() => get<FinanceOptions>('/api/finance/options'), [tick])
}

/** Every posted entry at the person's places; expenses waiting for a second person; those turned down. */
export function CashBookPage() {
  const ui = useUi()
  const query = useQuery()
  const [tick, setTick] = useState(0)
  const { data: o, error: oError } = useFinanceOptions(tick)
  const [status, setStatus] = useState<Entry['status']>((query.get('status') as Entry['status']) || 'posted')
  const [account, setAccount] = useState('')
  const [q, setQ] = useState('')
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [project, setProject] = useState(query.get('project') ?? '')
  const [page, setPage] = useState(1)
  const [per, setPer] = useState(50)
  const [adding, setAdding] = useState(false)
  const [moving, setMoving] = useState(false)
  const [reversing, setReversing] = useState<Entry | null>(null)
  const [rejecting, setRejecting] = useState<Entry | null>(null)
  const [failed, setFailed] = useState<unknown>(null)
  const [notice, setNotice] = useState('')
  useEffect(() => {
    const s = query.get('status')
    if (s === 'posted' || s === 'waiting' || s === 'rejected') setStatus(s)
    if (query.get('new')) { setAdding(true); clearQuery() }
  }, [query])
  const params = new URLSearchParams({ status, page: String(page), per_page: String(per), ...(account ? { account_id: account } : {}), ...(q ? { q } : {}),
    ...(from ? { from } : {}), ...(to ? { to } : {}), ...(project ? { project_id: project } : {}) })
  const { data, loading, error } = useLoad(() => get<{ rows: Entry[]; total: number; sum_minor: number }>(`/api/finance/entries?${params}`), [params.toString(), tick])
  const refresh = () => setTick((x) => x + 1)
  const mine = (o?.accounts ?? []).filter((a) => a.can_manage && a.is_active)
  const columns: Column<Entry>[] = [
    { key: 'on', label: 'Date', render: (e) => <>{day(e.on)}{e.voucher_no && <div className={ui.muted}>{e.voucher_no}</div>}</> },
    { key: 'what', label: 'What', render: (e) => (
      <>{e.category?.name ?? o?.kinds[e.kind] ?? e.kind}{e.reverses_id && <> <Badge appearance="tint" color="warning">Reversal</Badge></>}
        {(e.party || e.reference) && <div className={ui.muted}>{[e.party, e.reference].filter(Boolean).join(' · ')}</div>}
        {e.note && <div className={ui.muted}>{e.note}</div>}
        {e.project && <div className={ui.muted}>For {e.project.name}</div>}</>) },
    { key: 'account', label: 'Account', render: (e) => <>{e.account.name}<div className={ui.muted}>{e.unit.name}</div></> },
    { key: 'in', label: 'In', render: (e) => (e.amount_minor > 0 ? money(e.amount_minor, e.currency) : '') },
    { key: 'out', label: 'Out', render: (e) => (e.amount_minor < 0 ? money(-e.amount_minor, e.currency) : '') },
    { key: 'by', label: 'By', render: (e) => <>{e.by ?? ''}{e.decided_by && <div className={ui.muted}>{status === 'rejected' ? 'Turned down' : 'Approved'} by {e.decided_by}</div>}
      {e.reject_reason && <div className={ui.muted}>{e.reject_reason}</div>}</> },
    { key: 'act', label: '', render: (e) => (
      <div className={ui.row}>
        {e.can_decide && <Button size="small" appearance="primary" onClick={() => { setFailed(null); post(`/api/finance/entries/${e.id}/approve`).then(refresh).catch(setFailed) }}>Approve</Button>}
        {e.can_decide && <Button size="small" onClick={() => setRejecting(e)}>Turn down…</Button>}
        {e.can_reverse && <Button size="small" onClick={() => setReversing(e)}>Reverse…</Button>}
      </div>) },
  ]
  if (oError) return <div className={ui.page}><ErrorBar error={oError} /></div>
  return (
    <div className={ui.page}>
      <PageHeader title="Cash book" intro="Money in and out of each account. An entry is never changed: a mistake is reversed. Expenses over the church's limit wait for a second person."
        actions={mine.length > 0 && <div className={ui.row}>
          <Button icon={<ArrowSwapRegular />} onClick={() => setMoving(true)} disabled={mine.length < 2}>Move money</Button>
          <Button appearance="primary" icon={<AddRegular />} onClick={() => setAdding(true)}>Income or expense</Button>
        </div>} />
      {o && o.accounts.length === 0 && <p className={ui.muted}>No money accounts yet. Add them on Money accounts and rules.</p>}
      <ErrorBar error={error ?? failed} />
      {project && <p className={ui.muted}>Only entries for one project. <Button size="small" appearance="transparent" onClick={() => { setProject(''); setPage(1) }}>Show all entries</Button></p>}
      {notice && <p role="status" className={ui.card}>{notice}</p>}
      <TabList selectedValue={status} onTabSelect={(_, d) => { setStatus(d.value as Entry['status']); setPage(1) }}>
        <Tab value="posted">Posted</Tab><Tab value="waiting">Waiting for approval</Tab><Tab value="rejected">Turned down</Tab>
      </TabList>
      <ListBar q={q} onQ={(v) => { setQ(v); setPage(1) }} label="Find who, reference or note" name="cash-book" total={data?.total ?? null} exportList="cashbook" exportQuery={params.toString()}>
        <Field label="Account"><Select value={account} onChange={(_, x) => { setAccount(x.value); setPage(1) }}>
          <option value="">All accounts</option>{(o?.accounts ?? []).map((a) => <option key={a.id} value={a.id}>{a.name} · {a.unit.name}</option>)}
        </Select></Field>
        <Field label="From"><Input type="date" value={from} onChange={(_, x) => { setFrom(x.value); setPage(1) }} /></Field>
        <Field label="Up to"><Input type="date" value={to} onChange={(_, x) => { setTo(x.value); setPage(1) }} /></Field>
      </ListBar>
      <div className={ui.card}>
        <DataTable label="Cash book" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={720} empty="Nothing here." />
        {data && data.total > 0 && <>
          <p className={ui.muted}>Net of these entries: {money(data.sum_minor, o?.currency ?? '')}</p>
          <Pager page={page} per={per} total={data.total} options={[25, 50, 100, 200]} onPage={setPage} onPer={(n) => { setPer(n); setPage(1) }} />
        </>}
      </div>
      {adding && o && <RecordEntry o={o} accounts={mine} onClose={() => setAdding(false)}
        onSaved={(waits) => { refresh(); setNotice(waits ? 'Saved. It waits for someone who approves payments there, and counts once approved.' : 'Saved to the cash book.') }} />}
      {moving && o && <MoveMoney o={o} accounts={mine} onClose={() => setMoving(false)} onSaved={refresh} />}
      {reversing && <ReasonDialog open title="Reverse this entry" what="Why is it reversed? Both the entry and its reversal stay in the cash book." submit="Reverse it"
        onClose={() => setReversing(null)} onSubmit={async (reason) => { await post(`/api/finance/entries/${reversing.id}/reverse`, { reason }); refresh() }} />}
      {rejecting && <ReasonDialog open title="Turn down this payment" what="Why is it turned down?" submit="Turn it down"
        onClose={() => setRejecting(null)} onSubmit={async (reason) => { await post(`/api/finance/entries/${rejecting.id}/reject`, { reason }); refresh() }} />}
    </div>
  )
}

function RecordEntry({ o, accounts, onClose, onSaved }: { o: FinanceOptions; accounts: Account[]; onClose: () => void; onSaved: (waits: boolean) => void }) {
  const ui = useUi()
  const [d, setD] = useState({ kind: 'expense', money_account_id: accounts[0]?.id ?? '', category_id: '', amount: '', on: today(), party: '', reference: '', note: '' })
  const [towards, setTowards] = useState('')
  const unitId = accounts.find((a) => a.id === d.money_account_id)?.unit.id ?? ''
  const cats = o.categories.filter((c) => c.kind === d.kind && c.is_active)
  const limit = o.settings.approval_over_minor
  return (
    <FormDialog open title="Income or expense" submit="Save" onClose={onClose}
      onSubmit={async () => {
        const r = await post<{ status: string }>('/api/finance/entries', { kind: d.kind, money_account_id: d.money_account_id, category_id: d.kind === 'giving' ? null : d.category_id,
          amount_minor: toMinor(d.amount), on: d.on, party: d.party || null, reference: d.reference || null, note: d.note || null,
          project_id: d.kind === 'giving' ? null : towards || null })
        onSaved(r.status === 'waiting')
      }}>
      <Field label="What is it?"><Select value={d.kind} onChange={(_, x) => setD({ ...d, kind: x.value, category_id: '' })}>
        <option value="expense">Money spent (an expense)</option><option value="income">Other income (not giving)</option>
        <option value="giving">Giving put into this account</option>
      </Select></Field>
      {d.kind === 'giving' && <p className={ui.muted}>Use this when counted giving goes into a cash box, bank or wallet. It adds to the account; the reports count the gifts themselves, not this.</p>}
      <div className={ui.row}>
        <Field label="Account" required><Select value={d.money_account_id} onChange={(_, x) => setD({ ...d, money_account_id: x.value })}>
          {accounts.map((a) => <option key={a.id} value={a.id}>{a.name} · {a.unit.name}</option>)}</Select></Field>
        {d.kind !== 'giving' && <Field label={d.kind === 'income' ? 'From' : 'Spent on'} required>
          <Select value={d.category_id} onChange={(_, x) => setD({ ...d, category_id: x.value })}>
            <option value="">Choose…</option>{cats.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</Select></Field>}
      </div>
      <div className={ui.row}>
        <Field label={`Amount (${o.currency})`} required
          hint={d.kind === 'expense' ? (limit === 0 ? 'Every expense waits for approval.' : `Over ${money(limit, o.currency)} waits for approval.`) : undefined}>
          <Input inputMode="decimal" value={d.amount} onChange={(_, x) => setD({ ...d, amount: x.value })} placeholder="0.00" style={{ maxWidth: '10rem' }} /></Field>
        <Field label="Date"><Input type="date" value={d.on} max={today()} onChange={(_, x) => setD({ ...d, on: x.value })} /></Field>
      </div>
      <div className={ui.row}>
        <Field label={d.kind === 'expense' ? 'Paid to' : 'Received from'}><Input value={d.party} onChange={(_, x) => setD({ ...d, party: x.value })} maxLength={120} /></Field>
        <Field label="Reference" hint="Receipt, invoice, cheque or transaction number."><Input value={d.reference} onChange={(_, x) => setD({ ...d, reference: x.value })} maxLength={60} /></Field>
      </div>
      {d.kind !== 'giving' && <TowardsProject unitId={unitId} value={towards} onChange={setTowards} label={d.kind === 'expense' ? 'For a project' : 'Towards a project'} />}
      <Field label="Note"><Input value={d.note} onChange={(_, x) => setD({ ...d, note: x.value })} maxLength={255} /></Field>
    </FormDialog>
  )
}

function MoveMoney({ o, accounts, onClose, onSaved }: { o: FinanceOptions; accounts: Account[]; onClose: () => void; onSaved: () => void }) {
  const ui = useUi()
  const [d, setD] = useState({ from_id: accounts[0]?.id ?? '', to_id: accounts[1]?.id ?? '', amount: '', on: today(), note: '' })
  return (
    <FormDialog open title="Move money between accounts" submit="Move it" onClose={onClose}
      onSubmit={async () => { await post('/api/finance/transfers', { from_id: d.from_id, to_id: d.to_id, amount_minor: toMinor(d.amount), on: d.on, note: d.note || null }); onSaved() }}>
      <p className={ui.muted}>For example, cash from the offering taken to the bank. Nothing is spent: it only moves.</p>
      <div className={ui.row}>
        <Field label="From"><Select value={d.from_id} onChange={(_, x) => setD({ ...d, from_id: x.value })}>
          {accounts.map((a) => <option key={a.id} value={a.id}>{a.name} · {a.unit.name} ({money(a.balance_minor, o.currency)})</option>)}</Select></Field>
        <Field label="To"><Select value={d.to_id} onChange={(_, x) => setD({ ...d, to_id: x.value })}>
          {accounts.map((a) => <option key={a.id} value={a.id}>{a.name} · {a.unit.name}</option>)}</Select></Field>
      </div>
      <div className={ui.row}>
        <Field label={`Amount (${o.currency})`} required><Input inputMode="decimal" value={d.amount} onChange={(_, x) => setD({ ...d, amount: x.value })} placeholder="0.00" style={{ maxWidth: '10rem' }} /></Field>
        <Field label="Date"><Input type="date" value={d.on} max={today()} onChange={(_, x) => setD({ ...d, on: x.value })} /></Field>
      </div>
      <Field label="Note"><Input value={d.note} onChange={(_, x) => setD({ ...d, note: x.value })} maxLength={255} /></Field>
    </FormDialog>
  )
}

/** Money each place sends up to a place above it, and the place above confirming it came in. */
export function RemittancesPage() {
  const ui = useUi()
  const query = useQuery()
  const [tick, setTick] = useState(0)
  const { data: o } = useFinanceOptions(tick)
  const [status, setStatus] = useState<Remit['status']>((query.get('status') as Remit['status']) || 'sent')
  const [page, setPage] = useState(1)
  const [per, setPer] = useState(50)
  const [sending, setSending] = useState(false)
  const [receiving, setReceiving] = useState<Remit | null>(null)
  const [withdrawing, setWithdrawing] = useState<Remit | null>(null)
  useEffect(() => { if (query.get('new')) { setSending(true); clearQuery() } }, [query])
  const params = new URLSearchParams({ status, page: String(page), per_page: String(per) })
  const { data, loading, error } = useLoad(() => get<{ rows: Remit[]; total: number }>(`/api/remittances?${params}`), [params.toString(), tick])
  const refresh = () => setTick((x) => x + 1)
  const columns: Column<Remit>[] = [
    { key: 'period', label: 'For', render: (r) => <>{monthLabel(r.period)}{r.number && <div className={ui.muted}>{r.number}</div>}</> },
    { key: 'from', label: 'From', render: (r) => r.from.name },
    { key: 'to', label: 'To', render: (r) => r.to.name },
    { key: 'amount', label: 'Amount', render: (r) => money(r.amount_minor, r.currency) },
    { key: 'sent', label: 'Sent', render: (r) => <>{day(r.sent_on)} · {o?.methods[r.method] ?? r.method}{r.reference && <div className={ui.muted}>{r.reference}</div>}</> },
    { key: 'who', label: 'By', render: (r) => <>{r.sent_by ?? ''}{r.received_by && <div className={ui.muted}>Received by {r.received_by}</div>}
      {r.withdraw_reason && <div className={ui.muted}>{r.withdraw_reason}</div>}</> },
    { key: 'act', label: '', render: (r) => (
      <div className={ui.row}>
        {r.can_receive && <Button size="small" appearance="primary" onClick={() => setReceiving(r)}>It came in…</Button>}
        {r.can_withdraw && <Button size="small" onClick={() => setWithdrawing(r)}>Withdraw…</Button>}
      </div>) },
  ]
  const senders = (o?.accounts ?? []).filter((a) => a.can_manage && a.is_active)
  return (
    <div className={ui.page}>
      <PageHeader title="Remittances" intro="Money a place sends to a place above it (its district, area or head office). The place above confirms it came in."
        actions={senders.length > 0 && <Button appearance="primary" icon={<AddRegular />} onClick={() => setSending(true)}>Send a remittance</Button>} />
      <ErrorBar error={error} />
      <TabList selectedValue={status} onTabSelect={(_, d) => { setStatus(d.value as Remit['status']); setPage(1) }}>
        <Tab value="sent">Not yet received</Tab><Tab value="received">Received</Tab><Tab value="withdrawn">Withdrawn</Tab>
      </TabList>
      <div className={ui.card}>
        <DataTable label="Remittances" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={820} empty="None here." />
        {data && data.total > 0 && <Pager page={page} per={per} total={data.total} options={[25, 50, 100]} onPage={setPage} onPer={(n) => { setPer(n); setPage(1) }} />}
      </div>
      {sending && o && <SendRemittance o={o} accounts={senders} onClose={() => setSending(false)} onSaved={refresh} />}
      {receiving && o && <ReceiveRemittance r={receiving} accounts={o.accounts.filter((a) => a.unit.id === receiving.to.id && a.can_manage && a.is_active)}
        onClose={() => setReceiving(null)} onSaved={refresh} />}
      {withdrawing && <ReasonDialog open title="Withdraw this remittance" what="Why? The money goes back into the account it was sent from." submit="Withdraw it"
        onClose={() => setWithdrawing(null)} onSubmit={async (reason) => { await post(`/api/remittances/${withdrawing.id}/withdraw`, { reason }); refresh() }} />}
    </div>
  )
}

function SendRemittance({ o, accounts, onClose, onSaved }: { o: FinanceOptions; accounts: Account[]; onClose: () => void; onSaved: () => void }) {
  const ui = useUi()
  const lastMonth = (() => { const n = new Date(); n.setDate(1); n.setMonth(n.getMonth() - 1); return n.toISOString().slice(0, 7) })()
  const [d, setD] = useState({ from_account_id: accounts[0]?.id ?? '', to_unit_id: '', period: lastMonth, amount: '', sent_on: today(), method: 'bank', reference: '', note: '' })
  const from = accounts.find((a) => a.id === d.from_account_id)
  const [due, setDue] = useState<{ due_minor: number | null; to: Named | null; above: Place[] } | null>(null)
  useEffect(() => {
    if (!from) return
    get<{ due_minor: number | null; to: Named | null; above: Place[] }>(`/api/remittances/due?unit_id=${from.unit.id}&period=${d.period}`).then((x) => {
      setDue(x)
      setD((v) => ({ ...v, to_unit_id: x.to?.id ?? x.above[0]?.id ?? '', amount: v.amount || (x.due_minor ? decimal(x.due_minor) : '') }))
    }).catch(() => setDue(null))
  }, [from?.unit.id, d.period]) // eslint-disable-line react-hooks/exhaustive-deps
  return (
    <FormDialog open title="Send a remittance" submit="Record it as sent" onClose={onClose}
      onSubmit={async () => {
        await post('/api/remittances', { from_account_id: d.from_account_id, to_unit_id: d.to_unit_id, period: d.period, amount_minor: toMinor(d.amount), sent_on: d.sent_on,
          method: d.method, reference: d.reference || null, note: d.note || null })
        onSaved()
      }}>
      <div className={ui.row}>
        <Field label="Paid from"><Select value={d.from_account_id} onChange={(_, x) => setD({ ...d, from_account_id: x.value, amount: '' })}>
          {accounts.map((a) => <option key={a.id} value={a.id}>{a.name} · {a.unit.name}</option>)}</Select></Field>
        <Field label="For the month"><Input type="month" value={d.period} onChange={(_, x) => setD({ ...d, period: x.value, amount: '' })} /></Field>
      </div>
      <Field label="Sent to"><Select value={d.to_unit_id} onChange={(_, x) => setD({ ...d, to_unit_id: x.value })}>
        {(due?.above ?? []).map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</Select></Field>
      {due?.due_minor != null && <p className={ui.muted}>By the church's rule this place owes {money(due.due_minor, o.currency)} for {monthLabel(d.period)}{' '}
        ({o.settings.remit_percent}% of the giving recorded there that month).</p>}
      <div className={ui.row}>
        <Field label={`Amount (${o.currency})`} required><Input inputMode="decimal" value={d.amount} onChange={(_, x) => setD({ ...d, amount: x.value })} placeholder="0.00" style={{ maxWidth: '10rem' }} /></Field>
        <Field label="Sent on"><Input type="date" value={d.sent_on} max={today()} onChange={(_, x) => setD({ ...d, sent_on: x.value })} /></Field>
      </div>
      <div className={ui.row}>
        <Field label="How"><Select value={d.method} onChange={(_, x) => setD({ ...d, method: x.value })}>
          {Object.entries(o.methods).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select></Field>
        <Field label="Reference" required={d.method !== 'cash'}><Input value={d.reference} onChange={(_, x) => setD({ ...d, reference: x.value })} maxLength={60} /></Field>
      </div>
      <Field label="Note"><Input value={d.note} onChange={(_, x) => setD({ ...d, note: x.value })} maxLength={255} /></Field>
    </FormDialog>
  )
}

function ReceiveRemittance({ r, accounts, onClose, onSaved }: { r: Remit; accounts: Account[]; onClose: () => void; onSaved: () => void }) {
  const [account, setAccount] = useState(accounts[0]?.id ?? '')
  return (
    <FormDialog open title={`${money(r.amount_minor, r.currency)} from ${r.from.name}`} submit="Confirm it came in" onClose={onClose}
      onSubmit={async () => { await post(`/api/remittances/${r.id}/receive`, { account_id: account }); onSaved() }}>
      {accounts.length === 0 ? <p>{r.to.name} has no money account yet. Add one on Money accounts and rules.</p> : (
        <Field label="Into which account?"><Select value={account} onChange={(_, x) => setAccount(x.value)}>
          {accounts.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}</Select></Field>
      )}
    </FormDialog>
  )
}

type BudgetRow = { id: string; name: string; kind: 'income' | 'expense'; budget_minor: number; actual_minor: number }

/** A place's plan for the year per category, against what actually came in or went out. */
export function BudgetsPage() {
  const ui = useUi()
  const { data: o, error: oError } = useFinanceOptions()
  const [unit, setUnit] = useState('')
  const [year, setYear] = useState(new Date().getFullYear())
  const [tick, setTick] = useState(0)
  const [edit, setEdit] = useState<Record<string, string> | null>(null)
  const [failed, setFailed] = useState<unknown>(null)
  const place = unit || o?.see_at[0]?.id || o?.manage_at[0]?.id || ''
  const { data, error } = useLoad(() => (place ? get<{ rows: BudgetRow[]; can_manage: boolean }>(`/api/finance/budget?unit_id=${place}&year=${year}`) : Promise.resolve(null)),
    [place, year, tick])
  if (oError) return <div className={ui.page}><ErrorBar error={oError} /></div>
  if (!o) return <Loading />
  const places = [...new Map([...o.see_at, ...o.manage_at].map((p) => [p.id, p])).values()]
  const cur = o.currency
  const section = (kind: 'income' | 'expense') => (data?.rows ?? []).filter((r) => r.kind === kind)
  const save = () => {
    setFailed(null)
    const amounts = Object.fromEntries(Object.entries(edit ?? {}).map(([k, v]) => [k, toMinor(v)]))
    put('/api/finance/budget', { unit_id: place, year, amounts }).then(() => { setEdit(null); setTick((x) => x + 1) }).catch(setFailed)
  }
  const placeName = places.find((p) => p.id === place)?.name ?? ''
  const printRows = (['income', 'expense'] as const).flatMap((k) => section(k).map((r) => [k === 'income' ? 'Income' : 'Expense', r.name, money(r.budget_minor, cur),
    money(r.actual_minor, cur), money(r.budget_minor - r.actual_minor, cur)]))
  return (
    <div className={ui.page}>
      <PageHeader title="Budgets" intro="What a place plans to receive and spend in the year, against what actually happened."
        actions={<div className={ui.row}>
          {data && <Button icon={<PrintRegular />} onClick={() => printSheet('Budget', [`${placeName} · ${year}`], ['', 'Category', 'Budget', 'Actual', 'Left'], printRows)}>Print</Button>}
          {data?.can_manage && !edit && <Button appearance="primary" onClick={() => setEdit(Object.fromEntries(data.rows.map((r) => [r.id, r.budget_minor ? decimal(r.budget_minor) : ''])))}>Change the budget</Button>}
          {edit && <><Button onClick={() => setEdit(null)}>Cancel</Button><Button appearance="primary" onClick={save}>Save the budget</Button></>}
        </div>} />
      <div className={ui.row} style={{ alignItems: 'end' }}>
        {places.length > 1 && <Field label="Place"><Select value={place} onChange={(_, x) => { setUnit(x.value); setEdit(null) }}>
          {places.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</Select></Field>}
        <Field label="Year"><Input type="number" value={String(year)} onChange={(_, x) => { setYear(Number(x.value) || year); setEdit(null) }} style={{ maxWidth: '7rem' }} /></Field>
      </div>
      <ErrorBar error={error ?? failed} />
      {o.categories.length === 0 && <p className={ui.muted}>No categories yet. Add them on Money accounts and rules.</p>}
      {(['income', 'expense'] as const).map((kind) => section(kind).length > 0 && (
        <div key={kind} className={ui.card} style={{ overflowX: 'auto' }}>
          <h3 style={{ marginTop: 0 }}>{kind === 'income' ? 'Income (other than giving)' : 'Expenses'}</h3>
          <table style={{ borderCollapse: 'collapse', width: '100%' }}>
            <thead><tr>{['Category', `Budget (${cur})`, 'Actual', kind === 'income' ? 'Still to come' : 'Left'].map((h) => <th key={h} style={{ textAlign: 'left', padding: '6px 8px' }}>{h}</th>)}</tr></thead>
            <tbody>{section(kind).map((r) => (
              <tr key={r.id}>
                <td style={{ padding: '6px 8px' }}>{r.name}</td>
                <td style={{ padding: '6px 8px' }}>{edit
                  ? <Input aria-label={`Budget for ${r.name}`} inputMode="decimal" value={edit[r.id] ?? ''} onChange={(_, x) => setEdit({ ...edit, [r.id]: x.value })} style={{ maxWidth: '9rem' }} />
                  : money(r.budget_minor, cur)}</td>
                <td style={{ padding: '6px 8px' }}>{money(r.actual_minor, cur)}</td>
                <td style={{ padding: '6px 8px', color: r.budget_minor > 0 && r.actual_minor > r.budget_minor && kind === 'expense' ? 'var(--colorPaletteRedForeground1)' : undefined }}>
                  {r.budget_minor > 0 ? money(r.budget_minor - r.actual_minor, cur) : ''}</td>
              </tr>
            ))}</tbody>
          </table>
        </div>
      ))}
    </div>
  )
}

type Statement = { place: string; from: string; to: string; currency: string; giving: { name: string; amount_minor: number }[]; income: { name: string; amount_minor: number }[]
  remittances_in_minor: number; expenses: { name: string; amount_minor: number }[]; remittances_out_minor: number; total_in_minor: number; total_out_minor: number; surplus_minor: number }

/** Income and expenditure for a place and those under it: giving by fund, other income, expenses, remittances. */
export function IncomeExpenditurePage() {
  const ui = useUi()
  const { data: o } = useFinanceOptions()
  const now = new Date()
  const [unit, setUnit] = useState('')
  const [from, setFrom] = useState(`${now.getFullYear()}-01-01`)
  const [to, setTo] = useState(today())
  const [data, setData] = useState<Statement | null>(null)
  const [error, setError] = useState<unknown>(null)
  const place = unit || o?.see_at[0]?.id || ''
  const load = () => { setError(null); get<Statement>(`/api/finance/statement?unit_id=${place}&from=${from}&to=${to}`).then(setData).catch(setError) }
  const lines = (s: Statement): string[][] => {
    const m = (n: number) => money(n, s.currency)
    return [
      ...(s.giving.length ? [['Giving', ''], ...s.giving.map((g) => [`   ${g.name}`, m(g.amount_minor)])] : []),
      ...(s.income.length ? [['Other income', ''], ...s.income.map((g) => [`   ${g.name}`, m(g.amount_minor)])] : []),
      ...(s.remittances_in_minor ? [['Remittances received', m(s.remittances_in_minor)]] : []),
      ['Total in', m(s.total_in_minor)],
      ...(s.expenses.length ? [['Expenses', ''], ...s.expenses.map((g) => [`   ${g.name}`, m(g.amount_minor)])] : []),
      ...(s.remittances_out_minor ? [['Remittances sent', m(s.remittances_out_minor)]] : []),
      ['Total out', m(s.total_out_minor)],
      [s.surplus_minor >= 0 ? 'Surplus' : 'Deficit', m(Math.abs(s.surplus_minor))],
    ]
  }
  const bold = new Set(['Giving', 'Other income', 'Expenses', 'Total in', 'Total out', 'Surplus', 'Deficit'])
  return (
    <div className={ui.page}>
      <PageHeader title="Income and expenditure" intro="For a place and every place under it. Money moving between those places is left out, so nothing counts twice."
        actions={data && <Button icon={<PrintRegular />} onClick={() => printSheet('Income and expenditure', [`${data.place} · ${data.from} to ${data.to}`], ['', data.currency], lines(data))}>Print</Button>} />
      <div className={ui.row} style={{ alignItems: 'end' }}>
        {o && o.see_at.length > 1 && <Field label="Place"><Select value={place} onChange={(_, x) => setUnit(x.value)}>
          {o.see_at.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</Select></Field>}
        <Field label="From"><Input type="date" value={from} onChange={(_, x) => setFrom(x.value)} /></Field>
        <Field label="To"><Input type="date" value={to} onChange={(_, x) => setTo(x.value)} /></Field>
        <Button appearance="primary" onClick={load} disabled={!place}>Show</Button>
      </div>
      <ErrorBar error={error} />
      {data && (
        <div className={ui.card} style={{ maxWidth: '40rem' }}>
          <table style={{ borderCollapse: 'collapse', width: '100%' }}>
            <tbody>{lines(data).map(([a, b], i) => (
              <tr key={i} style={bold.has(a) ? { fontWeight: 600 } : undefined}>
                <td style={{ padding: '4px 8px', whiteSpace: 'pre' }}>{a}</td><td style={{ padding: '4px 8px', textAlign: 'right' }}>{b}</td>
              </tr>
            ))}</tbody>
          </table>
        </div>
      )}
    </div>
  )
}

/** Money accounts at each place, the church's money rules, and the income and expense categories. */
export function MoneyAccountsPage() {
  const ui = useUi()
  const [tick, setTick] = useState(0)
  const { data: o, error } = useFinanceOptions(tick)
  const [open, setOpen] = useState<Account | 'new' | null>(null)
  const [cat, setCat] = useState<Category | 'income' | 'expense' | null>(null)
  const [rules, setRules] = useState(false)
  const [failed, setFailed] = useState<unknown>(null)
  const refresh = () => setTick((x) => x + 1)
  if (error) return <div className={ui.page}><ErrorBar error={error} /></div>
  if (!o) return <Loading />
  const columns: Column<Account>[] = [
    { key: 'name', label: 'Account', render: (a) => (
      <>{a.can_manage ? <Button appearance="transparent" style={{ padding: 0, minWidth: 0 }} onClick={() => setOpen(a)}>{a.name}</Button> : a.name}
        {!a.is_active && <> <Badge appearance="tint">Closed</Badge></>}</>) },
    { key: 'kind', label: 'Kind', render: (a) => <>{o.account_kinds[a.kind] ?? a.kind}{(a.provider || a.number_end) && <div className={ui.muted}>{[a.provider, a.number_end && `…${a.number_end}`].filter(Boolean).join(' ')}</div>}</> },
    { key: 'place', label: 'Place', render: (a) => a.unit.name },
    { key: 'balance', label: 'Balance', render: (a) => money(a.balance_minor, o.currency) },
  ]
  const s = o.settings
  return (
    <div className={ui.page}>
      <PageHeader title="Money accounts and rules" intro="Where each place keeps money, when a payment needs a second person, and what is sent up each month."
        actions={o.manage_at.length > 0 && <Button appearance="primary" icon={<AddRegular />} onClick={() => setOpen('new')}>Add an account</Button>} />
      <ErrorBar error={failed} />
      <div className={ui.card}><DataTable label="Money accounts" columns={columns} rows={o.accounts} minWidth={600} empty="No money accounts yet." /></div>
      <div className={ui.card}>
        <h3 style={{ marginTop: 0 }}>Rules</h3>
        <p>{s.approval_over_minor === 0 ? 'Every expense waits for someone who approves payments.' : `Expenses over ${money(s.approval_over_minor, o.currency)} wait for someone who approves payments.`}</p>
        <p>{s.remit_percent ? `Each place sends ${s.remit_percent}% of its giving every month to ${(o.remit_to[s.remit_to ?? ''] ?? '').toLowerCase()}.` : 'No monthly share is set; remittances are entered as sent.'}</p>
        {o.can_keep_rules && <Button onClick={() => setRules(true)}>Change the rules</Button>}
      </div>
      <div className={ui.card}>
        <div className={ui.row} style={{ justifyContent: 'space-between' }}>
          <h3 style={{ margin: 0 }}>Categories</h3>
          {o.can_keep_rules && <div className={ui.row}>
            <Button onClick={() => { setFailed(null); post('/api/finance/categories/usual').then(refresh).catch(setFailed) }}>Add the usual categories</Button>
            <Button onClick={() => setCat('income')}>Add income</Button><Button onClick={() => setCat('expense')}>Add an expense</Button>
          </div>}
        </div>
        {(['income', 'expense'] as const).map((k) => (
          <p key={k}><strong>{k === 'income' ? 'Income' : 'Expenses'}:</strong>{' '}
            {o.categories.filter((c) => c.kind === k).map((c, i) => (
              <span key={c.id}>{i > 0 && ', '}{o.can_keep_rules
                ? <Button appearance="transparent" size="small" style={{ padding: 0, minWidth: 0 }} onClick={() => setCat(c)}>{c.name}{!c.is_active && ' (closed)'}</Button>
                : c.name}</span>))}
            {o.categories.filter((c) => c.kind === k).length === 0 && <span className={ui.muted}>none yet</span>}</p>
        ))}
      </div>
      {open && <AccountDialog o={o} account={open === 'new' ? null : open} onClose={() => setOpen(null)} onSaved={refresh} />}
      {cat && <CategoryDialog cat={typeof cat === 'string' ? null : cat} kind={typeof cat === 'string' ? cat : cat.kind} onClose={() => setCat(null)} onSaved={refresh} />}
      {rules && <RulesDialog o={o} onClose={() => setRules(false)} onSaved={refresh} />}
    </div>
  )
}

function AccountDialog({ o, account, onClose, onSaved }: { o: FinanceOptions; account: Account | null; onClose: () => void; onSaved: () => void }) {
  const ui = useUi()
  const [d, setD] = useState({ unit_id: account?.unit.id ?? o.manage_at[0]?.id ?? '', name: account?.name ?? '', kind: account?.kind ?? 'cash',
    provider: account?.provider ?? '', number_end: account?.number_end ?? '', is_active: account?.is_active ?? true })
  return (
    <FormDialog open title={account ? account.name : 'Add a money account'} submit="Save" onClose={onClose}
      onSubmit={async () => { if (account) await patch(`/api/finance/accounts/${account.id}`, d); else await post('/api/finance/accounts', d); onSaved() }}>
      {!account && <Field label="Place"><Select value={d.unit_id} onChange={(_, x) => setD({ ...d, unit_id: x.value })}>
        {o.manage_at.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</Select></Field>}
      <div className={ui.row}>
        <Field label="Kind"><Select value={d.kind} onChange={(_, x) => setD({ ...d, kind: x.value })}>
          {Object.entries(o.account_kinds).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select></Field>
        <Field label="Name" required><Input value={d.name} onChange={(_, x) => setD({ ...d, name: x.value })} maxLength={80} placeholder="Cash box" /></Field>
      </div>
      {d.kind !== 'cash' && <div className={ui.row}>
        <Field label={d.kind === 'bank' ? 'Bank' : 'Network'}><Input value={d.provider} onChange={(_, x) => setD({ ...d, provider: x.value })} maxLength={80} /></Field>
        <Field label="Last four digits" hint="Only to tell accounts apart; the full number is not kept.">
          <Input inputMode="numeric" value={d.number_end} onChange={(_, x) => setD({ ...d, number_end: x.value })} maxLength={20} style={{ maxWidth: '8rem' }} /></Field>
      </div>}
      {account && <Checkbox label="Open for new entries" checked={d.is_active} onChange={(_, x) => setD({ ...d, is_active: !!x.checked })} />}
    </FormDialog>
  )
}

function CategoryDialog({ cat, kind, onClose, onSaved }: { cat: Category | null; kind: 'income' | 'expense'; onClose: () => void; onSaved: () => void }) {
  const [name, setName] = useState(cat?.name ?? '')
  const [open, setOpen] = useState(cat?.is_active ?? true)
  return (
    <FormDialog open title={cat ? cat.name : kind === 'income' ? 'Add an income category' : 'Add an expense category'} submit="Save" onClose={onClose}
      onSubmit={async () => { const d = { name, kind, is_active: open }; if (cat) await patch(`/api/finance/categories/${cat.id}`, d); else await post('/api/finance/categories', d); onSaved() }}>
      <Field label="Name" required><Input value={name} onChange={(_, x) => setName(x.value)} maxLength={80} /></Field>
      {cat && <Checkbox label="Open for new entries" checked={open} onChange={(_, x) => setOpen(!!x.checked)} />}
    </FormDialog>
  )
}

function RulesDialog({ o, onClose, onSaved }: { o: FinanceOptions; onClose: () => void; onSaved: () => void }) {
  const ui = useUi()
  const s = o.settings
  const [limit, setLimit] = useState(s.approval_over_minor ? decimal(s.approval_over_minor) : '0')
  const [share, setShare] = useState(s.remit_percent != null)
  const [pct, setPct] = useState(s.remit_percent != null ? String(s.remit_percent) : '10')
  const [to, setTo] = useState(s.remit_to ?? 'district')
  return (
    <FormDialog open title="Money rules" submit="Save the rules" onClose={onClose}
      onSubmit={async () => {
        await put('/api/finance/settings', { approval_over_minor: toMinor(limit), remit_percent: share ? Number(pct) : null, remit_to: share ? to : null })
        onSaved()
      }}>
      <Field label={`Expenses over this wait for approval (${o.currency})`} hint="0: every expense waits for someone who approves payments.">
        <Input inputMode="decimal" value={limit} onChange={(_, x) => setLimit(x.value)} style={{ maxWidth: '10rem' }} /></Field>
      <Checkbox label="Each place sends a share of its giving up every month" checked={share} onChange={(_, x) => setShare(!!x.checked)} />
      {share && <div className={ui.row}>
        <Field label="Share (%)"><Input inputMode="decimal" value={pct} onChange={(_, x) => setPct(x.value)} style={{ maxWidth: '6rem' }} /></Field>
        <Field label="Sent to"><Select value={to} onChange={(_, x) => setTo(x.value)}>
          {Object.entries(o.remit_to).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select></Field>
      </div>}
    </FormDialog>
  )
}
