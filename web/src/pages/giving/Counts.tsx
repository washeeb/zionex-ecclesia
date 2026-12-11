import { Badge, Button, Field, Input, MessageBar, MessageBarBody, Select, Tab, TabList } from '@fluentui/react-components'
import { AddRegular, PrintRegular } from '@fluentui/react-icons'
import { Card, DataTable, Pager, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react'
import { get, patch, post } from '../../api'
import { printSheet } from '../../components/sheet'
import { ErrorBar, FormDialog, Loading, PageHeader, ReasonDialog, useUi } from '../../components/ui'
import { clearQuery, go, useQuery } from '../../router'
import { money } from '../events/Events'
import { useGivingOptions } from './Gifts'
import { coin, toMinor, type Count } from './types'

const day = (d: string) => new Date(`${d}T12:00:00`).toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })
const STATUS = { open: 'Being counted', confirmed: 'Confirmed', cancelled: 'Cancelled' } as const

/** A service's cash: counted by one person, confirmed by another; confirming posts the gifts. */
export function CountsPage() {
  const ui = useUi()
  const query = useQuery()
  const { data: o } = useGivingOptions()
  const [tab, setTab] = useState<'open' | 'confirmed' | 'cancelled'>('open')
  const [page, setPage] = useState(1)
  const [per, setPer] = useState(50)
  const [starting, setStarting] = useState(false)
  useEffect(() => { if (query.get('new')) { setStarting(true); clearQuery() } }, [query])
  const params = new URLSearchParams({ status: tab, page: String(page), per_page: String(per) })
  const { data, loading, error } = useLoad(() => get<{ rows: Count[]; total: number; open: number }>(`/api/offering-counts?${params}`), [params.toString()])
  const columns: Column<Count>[] = [
    { key: 'on', label: 'Day', render: (c) => <><Button appearance="transparent" style={{ padding: 0, minWidth: 0 }} onClick={() => go(`/offering-counts/${c.id}`)}>{day(c.counted_on)}</Button>{c.number && <div className={ui.muted}>{c.number}</div>}</> },
    { key: 'service', label: 'Service', render: (c) => c.service ?? '' },
    { key: 'place', label: 'Place', render: (c) => c.unit.name },
    { key: 'total', label: 'Total', render: (c) => money(c.total_minor, c.currency) },
    { key: 'by', label: 'Counted by', render: (c) => c.counted_by ?? '' },
    { key: 'ok', label: 'Confirmed by', render: (c) => c.confirmed_by ?? (c.can_confirm ? <Badge appearance="tint" color="warning">Waiting for you</Badge> : '') },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Offering counts" intro="The cash from a service, counted by one person and confirmed by a second. Confirming records a gift for each fund."
        actions={o && o.record_at.length > 0 && <Button appearance="primary" icon={<AddRegular />} onClick={() => setStarting(true)}>Start a count</Button>} />
      <ErrorBar error={error} />
      <TabList selectedValue={tab} onTabSelect={(_, d) => { setTab(d.value as typeof tab); setPage(1) }}>
        <Tab value="open">Being counted{data && data.open > 0 ? ` (${data.open})` : ''}</Tab><Tab value="confirmed">Confirmed</Tab><Tab value="cancelled">Cancelled</Tab>
      </TabList>
      <div className={ui.card}>
        <DataTable label="Offering counts" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={680} empty="No counts here." />
        {data && data.total > 0 && <Pager page={page} per={per} total={data.total} options={[25, 50, 100]} onPage={setPage} onPer={(n) => { setPer(n); setPage(1) }} />}
      </div>
      {starting && o && (
        <StartCount places={o.record_at} onClose={() => setStarting(false)} />
      )}
    </div>
  )
}

function StartCount({ places, onClose }: { places: { id: string; name: string }[]; onClose: () => void }) {
  const [d, setD] = useState({ unit_id: places[places.length - 1]?.id ?? '', counted_on: new Date().toISOString().slice(0, 10), service: '' })
  return (
    <FormDialog open title="Start a count" submit="Start" onClose={onClose}
      onSubmit={async () => { const r = await post<{ id: string }>('/api/offering-counts', { ...d, lines: [] }); go(`/offering-counts/${r.id}`) }}>
      {places.length > 1 && <Field label="At"><Select value={d.unit_id} onChange={(_, x) => setD({ ...d, unit_id: x.value })}>{places.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</Select></Field>}
      <Field label="Day"><Input type="date" value={d.counted_on} onChange={(_, x) => setD({ ...d, counted_on: x.value })} /></Field>
      <Field label="Service" hint="Which service the money came from, e.g. Sunday first service."><Input value={d.service} onChange={(_, x) => setD({ ...d, service: x.value })} maxLength={80} /></Field>
    </FormDialog>
  )
}

/** The counting sheet: notes and coins, and how much of it is for each fund; both totals must agree to confirm. */
export function CountPage({ id }: { id: string }) {
  const ui = useUi()
  const { data: o, error: oError } = useGivingOptions()
  const [tick, setTick] = useState(0)
  const { data: c, error } = useLoad(() => get<Count>(`/api/offering-counts/${id}`), [id, tick])
  const [cash, setCash] = useState<Record<string, string>>({})
  const [lines, setLines] = useState<Record<string, string>>({})
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)
  const [failed, setFailed] = useState<unknown>(null)
  const [saved, setSaved] = useState(false)
  const [cancelling, setCancelling] = useState(false)
  // Fill the form from the saved count, but only when what is saved has changed: a reload that brings back the same
  // count must not wipe what the counter is typing. Done before the screen shows, so nothing typed can come first.
  const loaded = useRef('')
  useLayoutEffect(() => {
    if (!c) return
    const key = JSON.stringify([c.id, c.notes_coins, c.lines, c.note, c.status])
    if (key === loaded.current) return
    loaded.current = key
    setCash(Object.fromEntries(Object.entries(c.notes_coins ?? {}).map(([k, v]) => [k, String(v)])))
    setLines(Object.fromEntries(c.lines.map((l) => [l.fund_id, (l.amount_minor / 100).toFixed(2)])))
    setNote(c.note ?? '')
  }, [c])
  const cashTotal = useMemo(() => Object.entries(cash).reduce((s, [v, n]) => s + Number(v) * (Number(n) || 0), 0), [cash])
  const fundTotal = useMemo(() => Object.values(lines).reduce((s, a) => s + toMinor(a), 0), [lines])
  if (oError || error) return <div className={ui.page}><ErrorBar error={oError ?? error} /></div>
  if (!o || !c) return <Loading />
  const counted = o.cash.length > 0
  const funds = o.funds.filter((f) => f.is_active || c.lines.some((l) => l.fund_id === f.id))
  const body = () => ({ unit_id: c.unit.id, counted_on: c.counted_on, service: c.service, note: note || null,
    notes_coins: counted ? Object.fromEntries(Object.entries(cash).filter(([, n]) => Number(n) > 0).map(([v, n]) => [v, Number(n)])) : null,
    lines: Object.entries(lines).filter(([, a]) => toMinor(a) > 0).map(([fund_id, a]) => ({ fund_id, amount_minor: toMinor(a) })) })
  const run = async (f: () => Promise<unknown>) => {
    setBusy(true); setFailed(null); setSaved(false)
    try { await f(); setTick((x) => x + 1); setSaved(true) } catch (e) { setFailed(e) } finally { setBusy(false) }
  }
  const print = () => printSheet(`Offering count${c.number ? ` ${c.number}` : ''}: ${c.unit.name}`, [`${day(c.counted_on)}${c.service ? ` · ${c.service}` : ''}`,
    `Counted by ${c.counted_by ?? ''}${c.confirmed_by ? `; confirmed by ${c.confirmed_by}` : ''}`], ['', 'Amount'], [
    ...c.lines.map((l) => [o.funds.find((f) => f.id === l.fund_id)?.name ?? '', money(l.amount_minor, c.currency)]),
    ['Total', money(c.total_minor, c.currency)],
    ...Object.entries(c.notes_coins ?? {}).sort((a, b) => Number(b[0]) - Number(a[0])).map(([v, n]) => [`${coin(Number(v))} × ${n}`, money(Number(v) * n, c.currency)]),
  ])
  const ro = !c.can_edit
  return (
    <div className={ui.page}>
      <PageHeader title={`${day(c.counted_on)}${c.service ? ` · ${c.service}` : ''}`} intro={`${c.number ? `${c.number} · ` : ''}${c.unit.name} · ${STATUS[c.status]} · counted by ${c.counted_by ?? ''}${c.confirmed_by ? `, confirmed by ${c.confirmed_by}` : ''}`}
        actions={<div className={ui.row}>
          <Button icon={<PrintRegular />} onClick={print}>Print</Button>
          {c.can_edit && <Button onClick={() => setCancelling(true)}>Cancel the count</Button>}
        </div>} />
      {c.cancel_reason && <MessageBar intent="warning"><MessageBarBody>Cancelled: {c.cancel_reason}</MessageBarBody></MessageBar>}
      <div className={ui.row} style={{ alignItems: 'start' }}>
        {counted && (
          <Card title="Notes and coins">
            <div className={ui.form}>
              {o.cash.map((v) => (
                <div key={v} className={ui.row} style={{ alignItems: 'center' }}>
                  <span style={{ minWidth: '4rem', textAlign: 'right' }}>{coin(v)} ×</span>
                  <Input aria-label={`How many ${coin(v)}`} type="number" min={0} disabled={ro} value={cash[String(v)] ?? ''} style={{ maxWidth: '6rem' }}
                    onChange={(_, x) => setCash((was) => ({ ...was, [String(v)]: x.value }))} />
                  <span className={ui.muted}>{Number(cash[String(v)]) > 0 ? money(v * Number(cash[String(v)]), c.currency) : ''}</span>
                </div>
              ))}
              <strong>Cash counted: {money(cashTotal, c.currency)}</strong>
            </div>
          </Card>
        )}
        <Card title="For each fund">
          <div className={ui.form}>
            {funds.map((f) => (
              <Field key={f.id} label={f.name}>
                <Input inputMode="decimal" disabled={ro} value={lines[f.id] ?? ''} placeholder="0.00" style={{ maxWidth: '10rem' }} onChange={(_, x) => setLines((was) => ({ ...was, [f.id]: x.value }))} />
              </Field>
            ))}
            <strong>Total for the funds: {money(fundTotal, c.currency)}</strong>
            {counted && cashTotal !== fundTotal && <MessageBar intent="warning"><MessageBarBody>The cash and the funds differ by {money(Math.abs(cashTotal - fundTotal), c.currency)}.</MessageBarBody></MessageBar>}
            <Field label="Note"><Input disabled={ro} value={note} onChange={(_, x) => setNote(x.value)} maxLength={255} /></Field>
          </div>
        </Card>
      </div>
      <ErrorBar error={failed} />
      {saved && <MessageBar intent="success"><MessageBarBody>{c.status === 'confirmed' ? 'Confirmed: the gifts are recorded.' : 'Saved.'}</MessageBarBody></MessageBar>}
      {c.status === 'open' && (
        <div className={ui.row}>
          {c.can_edit && <Button disabledFocusable={busy} onClick={() => void run(() => patch(`/api/offering-counts/${c.id}`, body()))}>Save</Button>}
          {c.can_confirm && <Button appearance="primary" disabledFocusable={busy}
            onClick={() => void run(() => post(`/api/offering-counts/${c.id}/confirm`))}>Confirm the count as saved</Button>}
          <span className={ui.muted}>{c.can_confirm
            ? 'Check the figures as saved. Saving a change makes you the counter, and someone else then confirms.'
            : 'Someone other than the last person to save it confirms the count.'}</span>
        </div>
      )}
      <ReasonDialog open={cancelling} title="Cancel this count" what="Why is it cancelled?" submit="Cancel the count" onClose={() => setCancelling(false)}
        onSubmit={async (reason) => { await post(`/api/offering-counts/${c.id}/cancel`, { reason }); setTick((x) => x + 1) }} />
    </div>
  )
}
