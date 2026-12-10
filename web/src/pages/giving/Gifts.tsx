import { Badge, Button, Field, Input, Radio, RadioGroup, Select } from '@fluentui/react-components'
import { AddRegular, DismissRegular, PrintRegular, SearchRegular } from '@fluentui/react-icons'
import { DataTable, Pager, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useEffect, useState } from 'react'
import { get, post } from '../../api'
import { printSheet } from '../../components/sheet'
import { ErrorBar, FormDialog, ListBar, Loading, PageHeader, ReasonDialog, useUi } from '../../components/ui'
import { clearQuery, useQuery } from '../../router'
import { TowardsProject } from '../projects/Towards'
import { money } from '../events/Events'
import type { Named } from '../messages/types'
import { toMinor, type Gift, type GivingOptions } from './types'

const day = (d: string) => new Date(`${d}T12:00:00`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' })
const today = () => new Date().toISOString().slice(0, 10)

export function useGivingOptions() {
  return useLoad(() => get<GivingOptions>('/api/giving/options'), [])
}

/** Gifts at the places the person sees: filters, the total of what is shown, recording a gift, a receipt, reversing. */
export function GiftsPage() {
  const ui = useUi()
  const query = useQuery()
  const { data: o, error: oError } = useGivingOptions()
  const [q, setQ] = useState('')
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [fund, setFund] = useState('')
  const [method, setMethod] = useState('')
  const [project, setProject] = useState(query.get('project') ?? '')
  const [page, setPage] = useState(1)
  const [per, setPer] = useState(50)
  const [tick, setTick] = useState(0)
  const [adding, setAdding] = useState(false)
  const [open, setOpen] = useState<string | null>(null)
  useEffect(() => { if (query.get('new')) { setAdding(true); clearQuery() } }, [query])
  const params = new URLSearchParams({ ...(q ? { q } : {}), ...(from ? { from } : {}), ...(to ? { to } : {}), ...(fund ? { fund_id: fund } : {}),
    ...(method ? { method } : {}), ...(project ? { project_id: project } : {}), page: String(page), per_page: String(per) })
  const { data, loading, error } = useLoad(() => get<{ rows: Gift[]; total: number; sum_minor: number }>(`/api/giving?${params}`), [params.toString(), tick])
  if (oError) return <div className={ui.page}><ErrorBar error={oError} /></div>
  if (!o) return <Loading />
  const columns: Column<Gift>[] = [
    { key: 'on', label: 'Date', render: (g) => day(g.given_on) },
    { key: 'giver', label: 'From', render: (g) => (
      <Button appearance="transparent" style={{ padding: 0, minWidth: 0 }} onClick={() => setOpen(g.id)}>{g.giver}</Button>) },
    { key: 'fund', label: 'Fund', render: (g) => <>{g.fund.name}{g.project && <div className={ui.muted}>For {g.project.name}</div>}</> },
    { key: 'amount', label: 'Amount', render: (g) => <>{money(g.amount_minor, g.currency)}{g.reverses_id && <> <Badge appearance="tint" color="danger">Reversal</Badge></>}</> },
    { key: 'how', label: 'How', render: (g) => (o.method_labels ?? o.methods)[g.method] ?? g.method },
    { key: 'receipt', label: 'Receipt', render: (g) => g.receipt_no ?? '' },
    { key: 'place', label: 'Place', render: (g) => g.unit.name },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Gifts" intro="Tithes, offerings, seeds and other giving. A gift is never changed: a mistake is reversed, and both stay on the record."
        actions={o.record_at.length > 0 && o.funds.some((f) => f.is_active) && <Button appearance="primary" icon={<AddRegular />} onClick={() => setAdding(true)}>Record a gift</Button>} />
      <ErrorBar error={error} />
      {project && <p className={ui.muted}>Only gifts towards one project. <Button size="small" appearance="transparent" onClick={() => { setProject(''); setPage(1) }}>Show all gifts</Button></p>}
      {o.funds.length === 0 && <p className={ui.muted}>No funds yet. {o.can_keep_funds ? 'Add them on the Funds page first.' : 'Ask whoever keeps the funds to add them.'}</p>}
      <ListBar q={q} onQ={(v) => { setQ(v); setPage(1) }} label="Find a name, receipt or reference" name="gifts" total={data?.total ?? null} exportList="gifts" exportQuery={params.toString()}>
        <Input type="date" aria-label="Given from" value={from} onChange={(_, d) => { setFrom(d.value); setPage(1) }} />
        <Input type="date" aria-label="Given up to" value={to} onChange={(_, d) => { setTo(d.value); setPage(1) }} />
        <Select aria-label="Only this fund" value={fund} onChange={(_, d) => { setFund(d.value); setPage(1) }}>
          <option value="">All funds</option>{o.funds.map((f) => <option key={f.id} value={f.id}>{f.name}</option>)}
        </Select>
        <Select aria-label="Only given by" value={method} onChange={(_, d) => { setMethod(d.value); setPage(1) }}>
          <option value="">Any way</option>{Object.entries(o.methods).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
        </Select>
      </ListBar>
      {data && <p style={{ margin: 0 }}><strong>Total shown: {money(data.sum_minor, o.currency)}</strong></p>}
      <div className={ui.card}>
        <DataTable label="Gifts" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={760} empty="No gifts here." />
        {data && data.total > 0 && <Pager page={page} per={per} total={data.total} options={[25, 50, 100]} onPage={setPage} onPer={(n) => { setPer(n); setPage(1) }} />}
      </div>
      {adding && <RecordGift options={o} onClose={() => setAdding(false)} onSaved={(id) => { setTick((x) => x + 1); setOpen(id) }} />}
      {open && <GiftDialog id={open} options={o} onClose={() => setOpen(null)} onChanged={() => setTick((x) => x + 1)} />}
    </div>
  )
}

/** Record one gift: from a member, someone named, or nobody (anonymous); its fund, amount and how it came. */
export function RecordGift({ options: o, member, onClose, onSaved }: { options: GivingOptions; member?: Named; onClose: () => void; onSaved: (id: string) => void }) {
  const ui = useUi()
  const [who, setWho] = useState<'member' | 'name' | 'none'>('member')
  const [person, setPerson] = useState<Named | null>(member ?? null)
  const [towards, setTowards] = useState('')
  const [d, setD] = useState({ unit_id: o.record_at[o.record_at.length - 1]?.id ?? '', giver_name: '', fund_id: o.funds.find((f) => f.is_active)?.id ?? '',
    amount: '', method: 'cash', reference: '', given_on: today(), note: '' })
  // The member's open pledges to this fund: a gift can count towards one.
  const [pledges, setPledges] = useState<{ id: string; label: string }[]>([])
  const [pledge, setPledge] = useState('')
  const memberId = who === 'member' ? person?.id : undefined
  useEffect(() => {
    setPledge('')
    if (!memberId) { setPledges([]); return }
    get<{ rows: { id: string; fund: Named; amount_minor: number; given_minor: number; currency: string }[] }>(`/api/pledges?member_id=${memberId}`)
      .then((x) => setPledges(x.rows.filter((p) => p.fund.id === d.fund_id)
        .map((p) => ({ id: p.id, label: `${money(p.given_minor, p.currency)} of ${money(p.amount_minor, p.currency)} so far` }))))
      .catch(() => setPledges([]))
  }, [memberId, d.fund_id])
  const ask = d.method === 'momo' ? 'Mobile-money transaction ID' : d.method === 'cheque' ? 'Cheque number' : 'Payment reference'
  return (
    <FormDialog open title="Record a gift" submit="Record it" onClose={onClose}
      onSubmit={async () => {
        // Without these, the gift would go in as anonymous, and a giver who expects a receipt would get none.
        if (who === 'member' && !person) throw new Error('Choose the member, or pick "Anonymous".')
        if (who === 'name' && !d.giver_name.trim()) throw new Error('Write the giver\'s name, or pick "Anonymous".')
        const r = await post<{ id: string }>('/api/giving', { unit_id: d.unit_id, fund_id: d.fund_id, amount_minor: toMinor(d.amount), method: d.method,
          reference: d.method === 'cash' ? null : d.reference, given_on: d.given_on, note: d.note || null, pledge_id: pledge || null,
          member_id: who === 'member' ? person?.id ?? null : null, giver_name: who === 'name' ? d.giver_name : null, project_id: towards || null })
        onSaved(r.id)
      }}>
      {!member && (
        <RadioGroup layout="horizontal" value={who} onChange={(_, x) => setWho(x.value as typeof who)} aria-label="From">
          <Radio value="member" label="A member" /><Radio value="name" label="Someone else" /><Radio value="none" label="Anonymous" />
        </RadioGroup>
      )}
      {who === 'member' && !member && <MemberPick value={person} onChange={setPerson} />}
      {member && <span>From <strong>{member.name}</strong></span>}
      {who === 'name' && <Field label="Name" required><Input value={d.giver_name} onChange={(_, x) => setD({ ...d, giver_name: x.value })} maxLength={120} /></Field>}
      {o.record_at.length > 1 && (
        <Field label="Received at"><Select value={d.unit_id} onChange={(_, x) => setD({ ...d, unit_id: x.value })}>{o.record_at.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</Select></Field>
      )}
      <div className={ui.row}>
        <Field label="Fund" required>
          <Select value={d.fund_id} onChange={(_, x) => setD({ ...d, fund_id: x.value })}>{o.funds.filter((f) => f.is_active).map((f) => <option key={f.id} value={f.id}>{f.name}</option>)}</Select>
        </Field>
        <Field label={`Amount (${o.currency})`} required>
          <Input inputMode="decimal" value={d.amount} onChange={(_, x) => setD({ ...d, amount: x.value })} placeholder="0.00" style={{ maxWidth: '10rem' }} />
        </Field>
      </div>
      <div className={ui.row}>
        <Field label="How"><Select value={d.method} onChange={(_, x) => setD({ ...d, method: x.value })}>{Object.entries(o.methods).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select></Field>
        <Field label="Date"><Input type="date" value={d.given_on} max={today()} onChange={(_, x) => setD({ ...d, given_on: x.value })} /></Field>
      </div>
      <TowardsProject unitId={d.unit_id} value={towards} onChange={setTowards} />
      {pledges.length > 0 && (
        <Field label="Towards a pledge">
          <Select value={pledge} onChange={(_, x) => setPledge(x.value)}>
            <option value="">No</option>{pledges.map((p) => <option key={p.id} value={p.id}>Their pledge: {p.label}</option>)}
          </Select>
        </Field>
      )}
      {d.method !== 'cash' && <Field label={ask} required><Input value={d.reference} onChange={(_, x) => setD({ ...d, reference: x.value })} maxLength={60} /></Field>}
      <Field label="Note"><Input value={d.note} onChange={(_, x) => setD({ ...d, note: x.value })} maxLength={255} /></Field>
    </FormDialog>
  )
}

/** Find a member among those at the person's giving places (name, number or phone). */
export function MemberPick({ value, onChange }: { value: Named | null; onChange: (v: Named | null) => void }) {
  const ui = useUi()
  const [q, setQ] = useState('')
  const [found, setFound] = useState<(Named & { number: string; unit: string | null })[]>([])
  useEffect(() => {
    if (q.trim().length < 2) { setFound([]); return }
    const t = setTimeout(() => { void get<{ rows: (Named & { number: string; unit: string | null })[] }>(`/api/giving/people?q=${encodeURIComponent(q.trim())}`)
      .then((r) => setFound(r.rows)).catch(() => setFound([])) }, 250)
    return () => clearTimeout(t)
  }, [q])
  if (value) {
    return (
      <div className={ui.row}>
        <Button appearance="outline" icon={<DismissRegular />} iconPosition="after" aria-label={`Choose someone other than ${value.name}`} onClick={() => onChange(null)}>{value.name}</Button>
      </div>
    )
  }
  return (
    <>
      <Field label="Member" required>
        <Input contentBefore={<SearchRegular />} value={q} onChange={(_, d) => setQ(d.value)} placeholder="Name, number or phone" />
      </Field>
      {found.map((p) => (
        <div key={p.id} className={ui.row}>
          <Button size="small" onClick={() => { onChange({ id: p.id, name: p.name }); setQ('') }}>Choose</Button>
          <span>{p.name} <span className={ui.muted}>· {p.number}{p.unit ? ` · ${p.unit}` : ''}</span></span>
        </div>
      ))}
    </>
  )
}

/** One gift: its receipt to print, and reversing it with a reason. */
function GiftDialog({ id, options: o, onClose, onChanged }: { id: string; options: GivingOptions; onClose: () => void; onChanged: () => void }) {
  const ui = useUi()
  const { data: g, error } = useLoad(() => get<Gift>(`/api/giving/${id}`), [id])
  const [reversing, setReversing] = useState(false)
  const [sending, setSending] = useState(false)
  const [sent, setSent] = useState(false)
  if (!g) return <FormDialog open title="Gift" submit="Close" cancel={false} onClose={onClose} onSubmit={async () => undefined}><ErrorBar error={error} /></FormDialog>
  const print = () => printSheet(`Receipt ${g.receipt_no ?? ''}`.trim(), [g.church ?? '', `Received with thanks on ${day(g.given_on)}`], ['', ''], [
    ['From', g.giver], ['For', g.fund.name], ['Amount', money(g.amount_minor, g.currency)], ['How', (o.method_labels ?? o.methods)[g.method] ?? g.method],
    ...(g.reference ? [['Reference', g.reference]] : []), ['At', g.unit.name], ['Recorded by', g.by ?? ''],
  ])
  return (
    <>
      <FormDialog open={!reversing && !sending} title={g.receipt_no ? `Receipt ${g.receipt_no}` : 'Gift'} submit="Close" cancel={false} onClose={onClose} onSubmit={async () => undefined}>
        <div className={ui.form}>
          <span><strong>{money(g.amount_minor, g.currency)}</strong> to {g.fund.name}{g.reverses_id && ' (a reversal)'}</span>
          <span>From {g.giver} · {day(g.given_on)} · {(o.method_labels ?? o.methods)[g.method] ?? g.method}{g.reference ? ` · ${g.reference}` : ''}</span>
          <span className={ui.muted}>{g.unit.name}{g.by ? ` · recorded by ${g.by}` : ''}{g.note ? ` · ${g.note}` : ''}</span>
        </div>
        <div className={ui.row}>
          {g.receipt_no && g.amount_minor > 0 && <Button icon={<PrintRegular />} onClick={print}>Print the receipt</Button>}
          {g.receipt_no && g.amount_minor > 0 && o.record_at.some((p) => p.id === g.unit.id) && <Button onClick={() => setSending(true)}>Send the receipt…</Button>}
          {g.can_reverse && <Button onClick={() => setReversing(true)}>Reverse…</Button>}
        </div>
        {sent && <p role="status" style={{ margin: 0 }}>The receipt is on its way.</p>}
      </FormDialog>
      {sending && <SendDialog title={`Send receipt ${g.receipt_no}`} hint="Leave it empty to use the giver's number or address on record."
        onClose={() => setSending(false)} onSend={async (channel, to) => { await post(`/api/giving/${g.id}/send-receipt`, { channel, to: to || null }); setSent(true) }} />}
      <ReasonDialog open={reversing} title={`Reverse ${money(g.amount_minor, g.currency)} from ${g.giver}`} what="Why is it reversed?" submit="Reverse it" onClose={onClose}
        onSubmit={async (reason) => { await post(`/api/giving/${g.id}/reverse`, { reason }); onChanged() }} />
    </>
  )
}

/** Choose SMS or e-mail, and optionally where to: used for a receipt and a statement. */
export function SendDialog({ title, hint, typed = true, onClose, onSend }: { title: string; hint?: string; typed?: boolean; onClose: () => void
  onSend: (channel: 'sms' | 'email', to: string) => Promise<void> }) {
  const [channel, setChannel] = useState<'sms' | 'email'>('sms')
  const [to, setTo] = useState('')
  return (
    <FormDialog open title={title} submit="Send" onClose={onClose} onSubmit={() => onSend(channel, to)}>
      <Field label="Send by">
        <RadioGroup layout="horizontal" value={channel} onChange={(_, d) => setChannel(d.value as 'sms' | 'email')}>
          <Radio value="sms" label="SMS" /><Radio value="email" label="E-mail" />
        </RadioGroup>
      </Field>
      {typed && <Field label={channel === 'sms' ? 'Phone number' : 'E-mail address'} hint={hint}>
        <Input value={to} onChange={(_, d) => setTo(d.value)} type={channel === 'sms' ? 'tel' : 'email'} maxLength={150} />
      </Field>}
    </FormDialog>
  )
}
