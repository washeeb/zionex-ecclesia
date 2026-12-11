import { Badge, Button, Field, Input, Radio, RadioGroup, Select, Tab, TabList, Textarea } from '@fluentui/react-components'
import { AddRegular, ArrowLeftRegular, DismissRegular, SearchRegular } from '@fluentui/react-icons'
import { Card, DataTable, Pager, rememberPage, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useCallback, useEffect, useState } from 'react'
import { get, patch, post } from '../../api'
import { ErrorBar, FormDialog, ListBar, Loading, PageHeader, useUi } from '../../components/ui'
import { clearQuery, go, useQuery } from '../../router'
import { day } from '../care/Care'
import { money } from '../events/Events'

type Named = { id: string; name: string }
type Status = 'in_use' | 'on_loan' | 'in_repair' | 'disposed'
type Condition = 'good' | 'fair' | 'poor' | 'broken'
export type AssetRow = {
  id: string; number: string; name: string; kind: string; status: Status; condition: Condition; unit: Named; department: Named | null
  keeper: Named | null; serial_no: string | null; location: string | null; bought_on: string | null; cost_minor: number | null; currency: string
  loan: { borrower: string; due_on: string | null; late: boolean } | null
}
type Loan = {
  id: string; borrower: string; member_id: string | null; phone: string | null; out_on: string; due_on: string | null; returned_on: string | null
  returned_condition: Condition | null; note: string | null; late: boolean; lent_by?: string | null; received_by?: string | null
  asset?: { id: string; number: string; name: string; place: string | null }
}
type AssetFull = AssetRow & {
  description: string | null; supplier: string | null; disposed_on: string | null; disposed_how: string | null; disposed_for_minor: number | null
  disposed_reason: string | null; loans: Loan[]; history: { what: string; note: string; by: string | null; at: string }[]
  kinds: Record<string, string>; conditions: Record<string, string>; disposals: Record<string, string>
  can: { manage: boolean; report: boolean }
}
type Options = {
  places: { unit_id: string; name: string; department_id: string | null; department: string | null }[]
  kinds: Record<string, string>; conditions: Record<string, string>; disposals: Record<string, string>; currency: string; staff: Named[]
}

const STATUS: Record<Status, { label: string; color: 'brand' | 'warning' | 'informative' | 'subtle' }> = {
  in_use: { label: 'In use', color: 'brand' }, on_loan: { label: 'Lent out', color: 'warning' }, in_repair: { label: 'Being repaired', color: 'informative' },
  disposed: { label: 'Let go', color: 'subtle' },
}
const CONDITION: Record<Condition, { label: string; color: 'success' | 'informative' | 'warning' | 'danger' }> = {
  good: { label: 'Good', color: 'success' }, fair: { label: 'Fair', color: 'informative' }, poor: { label: 'Poor', color: 'warning' }, broken: { label: 'Broken', color: 'danger' },
}
const toMinor = (s: string) => (s.trim() ? Math.round(Number(s.replace(/,/g, '')) * 100) : null)
const today = () => new Date().toISOString().slice(0, 10)

function ConditionSelect({ value, onChange }: { value: string; onChange: (v: string) => void }) {
  return (
    <Field label="Condition">
      <Select value={value} onChange={(_, x) => onChange(x.value)}>
        {Object.entries(CONDITION).map(([k, v]) => <option key={k} value={k}>{v.label}</option>)}
      </Select>
    </Field>
  )
}

/** Church property and equipment at the person's places: where it is, who keeps it, what condition it is in. */
export function PropertyPage() {
  const ui = useUi()
  const query = useQuery()
  const [tab, setTab] = useState(query.get('mine') ? 'mine' : 'held')
  const [q, setQ] = useState('')
  const [kind, setKind] = useState('')
  const [page, setPage] = useState(1)
  const [per, setPer] = useState(50)
  const [adding, setAdding] = useState(false)
  useEffect(() => { if (query.get('new')) { setAdding(true); clearQuery() } }, [query])
  const params = new URLSearchParams({ ...(tab === 'mine' ? { mine: '1', status: 'held' } : { status: tab }), ...(q ? { q } : {}), ...(kind ? { kind } : {}) })
  const { data, loading, error } = useLoad(() => get<{ rows: AssetRow[]; total: number; value_minor: number; currency: string; can_add: boolean; kinds: Record<string, string> }>(
    `/api/property?${params}&page=${page}&per_page=${per}`), [params.toString(), page, per])
  const columns: Column<AssetRow>[] = [
    { key: 'name', label: 'Item', render: (a) => <>
      <a href={`/app/property/${a.id}`} onClick={(e) => { e.preventDefault(); go(`/property/${a.id}`) }}>{a.name}</a>
      <div style={{ fontSize: 12 }}>{a.number} · {data?.kinds[a.kind] ?? a.kind}</div></> },
    { key: 'place', label: 'Place', render: (a) => <>{a.unit.name}{(a.department || a.location) && <div style={{ fontSize: 12 }}>{[a.department?.name, a.location].filter(Boolean).join(' · ')}</div>}</> },
    { key: 'keeper', label: 'Kept by', render: (a) => a.keeper?.name ?? '' },
    { key: 'condition', label: 'Condition', render: (a) => <Badge appearance="tint" color={CONDITION[a.condition].color}>{CONDITION[a.condition].label}</Badge> },
    { key: 'status', label: 'Status', render: (a) => <>
      <Badge appearance="tint" color={STATUS[a.status].color}>{STATUS[a.status].label}</Badge>
      {a.loan && <div style={{ fontSize: 12 }}>To {a.loan.borrower}{a.loan.due_on ? `, back ${day(a.loan.due_on)}` : ''}{a.loan.late && <> <Badge appearance="tint" color="danger">Late</Badge></>}</div>}</> },
    { key: 'cost', label: 'Cost', render: (a) => (a.cost_minor !== null ? money(a.cost_minor, a.currency) : '') },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Property register" intro="The church's property and equipment: where each item is, who keeps it, its condition, and what is lent out."
        actions={data?.can_add && <Button appearance="primary" icon={<AddRegular />} onClick={() => setAdding(true)}>Add an item</Button>} />
      <ErrorBar error={error} />
      <TabList selectedValue={tab} onTabSelect={(_, d) => { setTab(String(d.value)); setPage(1) }}>
        <Tab value="held">Held</Tab><Tab value="on_loan">Lent out</Tab><Tab value="in_repair">Being repaired</Tab><Tab value="mine">Kept by me</Tab>
        <Tab value="disposed">Let go</Tab><Tab value="all">All</Tab>
      </TabList>
      <ListBar q={q} onQ={(v) => { setQ(v); setPage(1) }} label="Find an item, number, serial or place" name="property" total={data?.total ?? null} exportList="property"
        exportQuery={params.toString()}>
        <Select aria-label="Only this kind" value={kind} onChange={(_, d) => { setKind(d.value); setPage(1) }}>
          <option value="">Every kind</option>{Object.entries(data?.kinds ?? {}).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
        </Select>
      </ListBar>
      {data && data.value_minor > 0 && <p className={ui.muted} style={{ margin: 0 }}>What these cost: {money(data.value_minor, data.currency)}</p>}
      <div className={ui.card}>
        <DataTable label="Property" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={820}
          empty={q || kind ? 'No item matches.' : tab === 'held' ? 'No property on the register yet.' : 'None here.'} />
        {data && data.total > 0 && <Pager page={page} per={per} total={data.total} options={[25, 50, 100]} onPage={setPage} onPer={(n) => { setPer(n); setPage(1) }} />}
      </div>
      {adding && <AssetDialog onClose={() => setAdding(false)} onSaved={(id) => go(`/property/${id}`)} />}
    </div>
  )
}

/** Add an item, or change one (when `asset` is given). */
function AssetDialog({ asset, onClose, onSaved }: { asset?: AssetFull; onClose: () => void; onSaved: (id: string) => void }) {
  const [o, setO] = useState<Options | null>(null)
  const [failed, setFailed] = useState<unknown>(null)
  const [d, setD] = useState({
    place: '', name: asset?.name ?? '', kind: asset?.kind ?? 'other', description: asset?.description ?? '', serial_no: asset?.serial_no ?? '',
    location: asset?.location ?? '', keeper_id: asset?.keeper?.id ?? '', bought_on: asset?.bought_on ?? '', supplier: asset?.supplier ?? '',
    cost: asset?.cost_minor != null ? String(asset.cost_minor / 100) : '', condition: 'good',
  })
  useEffect(() => {
    void get<Options>('/api/property/options').then((x) => { setO(x); setD((v) => ({ ...v, place: v.place || (x.places[0] ? `${x.places[0].unit_id}|${x.places[0].department_id ?? ''}` : '') })) })
      .catch(setFailed)
  }, [])
  const set = (k: keyof typeof d) => (_: unknown, x: { value: string }) => setD({ ...d, [k]: x.value })
  return (
    <FormDialog open title={asset ? `Change ${asset.name}` : 'Add an item'} submit={asset ? 'Save' : 'Add it'} onClose={onClose}
      onSubmit={async () => {
        const cost = toMinor(d.cost)
        if (cost !== null && (Number.isNaN(cost) || cost < 0)) throw new Error('The cost is an amount, such as 8500.')
        const body = { name: d.name, kind: d.kind, description: d.description || null, serial_no: d.serial_no || null, location: d.location || null,
          keeper_id: d.keeper_id || null, bought_on: d.bought_on || null, supplier: d.supplier || null, cost_minor: cost }
        if (asset) { await patch(`/api/property/${asset.id}`, body); onSaved(asset.id); return }
        const [unit_id, department_id] = d.place.split('|')
        const r = await post<{ id: string }>('/api/property', { ...body, unit_id, department_id: department_id || null, condition: d.condition })
        onSaved(r.id)
      }}>
      <ErrorBar error={failed} />
      {!asset && <Field label="At" required>
        <Select value={d.place} onChange={set('place')}>
          {(o?.places ?? []).map((p) => <option key={`${p.unit_id}|${p.department_id ?? ''}`} value={`${p.unit_id}|${p.department_id ?? ''}`}>{p.name}{p.department ? ` · ${p.department}` : ''}</option>)}
        </Select>
      </Field>}
      <Field label="Item" required hint="Such as Yamaha keyboard, Plastic chairs (50), Toyota bus GR 1234-20."><Input value={d.name} onChange={set('name')} maxLength={150} /></Field>
      <Field label="Kind"><Select value={d.kind} onChange={set('kind')}>{Object.entries(o?.kinds ?? asset?.kinds ?? {}).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select></Field>
      <Field label="Kept at" hint="The room or building: Main hall, Store room, Pastor's office."><Input value={d.location} onChange={set('location')} maxLength={120} /></Field>
      <Field label="Kept by" hint="A member of staff who looks after it. They see it and can say what condition it is in.">
        <Select value={d.keeper_id} onChange={set('keeper_id')}><option value="">Nobody in particular</option>{(o?.staff ?? []).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</Select>
      </Field>
      {!asset && <ConditionSelect value={d.condition} onChange={(v) => setD({ ...d, condition: v })} />}
      <Field label="Serial or registration number"><Input value={d.serial_no} onChange={set('serial_no')} maxLength={80} /></Field>
      <Field label="Bought"><Input type="date" value={d.bought_on} max={today()} onChange={set('bought_on')} /></Field>
      <Field label={`Cost${o ? ` (${o.currency})` : ''}`} hint="Leave empty if it is not known, or it was a gift."><Input inputMode="decimal" value={d.cost} onChange={set('cost')} /></Field>
      <Field label="Bought from, or given by"><Input value={d.supplier} onChange={set('supplier')} maxLength={120} /></Field>
      <Field label="About it"><Textarea value={d.description} onChange={set('description')} /></Field>
    </FormDialog>
  )
}

/** Lend an item to a member, or to someone else (another church, a group). */
function LendDialog({ asset, onClose, onSaved }: { asset: AssetFull; onClose: () => void; onSaved: () => void }) {
  const ui = useUi()
  const [who, setWho] = useState<'member' | 'name'>('member')
  const [member, setMember] = useState<(Named & { phone: string | null }) | null>(null)
  const [q, setQ] = useState('')
  const [found, setFound] = useState<{ id: string; name: string; reference: string; phone: string | null; unit: Named }[]>([])
  const [d, setD] = useState({ name: '', phone: '', out_on: today(), due_on: '', note: '' })
  useEffect(() => {
    if (who !== 'member' || q.trim().length < 2) { setFound([]); return }
    const t = setTimeout(() => { void get<{ rows: typeof found }>(`/api/members?q=${encodeURIComponent(q.trim())}&per_page=8`).then((r) => setFound(r.rows)).catch(() => setFound([])) }, 250)
    return () => clearTimeout(t)
  }, [q, who])
  return (
    <FormDialog open title={`Lend ${asset.name}`} submit="Lend it" onClose={onClose}
      onSubmit={async () => {
        if (who === 'member' && !member) throw new Error('Choose the member, or pick "Someone else".')
        await post(`/api/property/${asset.id}/lend`, { member_id: who === 'member' ? member?.id : null, borrower_name: who === 'name' ? d.name : null,
          phone: d.phone || (who === 'member' ? member?.phone : null) || null, out_on: d.out_on, due_on: d.due_on || null, note: d.note || null })
        onSaved()
      }}>
      <RadioGroup layout="horizontal" value={who} onChange={(_, x) => setWho(x.value as typeof who)} aria-label="Lent to">
        <Radio value="member" label="A member" /><Radio value="name" label="Someone else" />
      </RadioGroup>
      {who === 'member' && (member
        ? <div className={ui.row}><Button appearance="outline" icon={<DismissRegular />} iconPosition="after" aria-label={`Choose someone other than ${member.name}`}
          onClick={() => setMember(null)}>{member.name}</Button></div>
        : <>
          <Field label="Member" required><Input contentBefore={<SearchRegular />} value={q} onChange={(_, x) => setQ(x.value)} placeholder="Name, number or phone" /></Field>
          {found.map((m) => (
            <div key={m.id} className={ui.row}>
              <Button size="small" onClick={() => { setMember({ id: m.id, name: m.name, phone: m.phone }); setQ('') }}>Choose</Button>
              <span>{m.name} <span className={ui.muted}>· {m.reference} · {m.unit.name}</span></span>
            </div>
          ))}
        </>)}
      {who === 'name' && <Field label="Name" required hint="A person, another church or a group."><Input value={d.name} onChange={(_, x) => setD({ ...d, name: x.value })} maxLength={120} /></Field>}
      <Field label="Phone"><Input value={d.phone} onChange={(_, x) => setD({ ...d, phone: x.value })} maxLength={30} inputMode="tel" placeholder={member?.phone ?? ''} /></Field>
      <div className={ui.row}>
        <Field label="Goes out"><Input type="date" value={d.out_on} max={today()} onChange={(_, x) => setD({ ...d, out_on: x.value })} /></Field>
        <Field label="Due back"><Input type="date" value={d.due_on} min={d.out_on} onChange={(_, x) => setD({ ...d, due_on: x.value })} /></Field>
      </div>
      <Field label="Note"><Input value={d.note} onChange={(_, x) => setD({ ...d, note: x.value })} maxLength={255} /></Field>
    </FormDialog>
  )
}

/** One step that asks for a condition and a note: back from a loan, back from repair, or the keeper saying how it is. */
function ConditionDialog({ title, submit, path, start, withDay, onClose, onSaved }: {
  title: string; submit: string; path: string; start: Condition; withDay?: boolean; onClose: () => void; onSaved: () => void
}) {
  const [d, setD] = useState({ condition: start as string, note: '', on: today() })
  return (
    <FormDialog open title={title} submit={submit} onClose={onClose}
      onSubmit={async () => { await post(path, { condition: d.condition, note: d.note || null, ...(withDay ? { on: d.on } : {}) }); onSaved() }}>
      <ConditionSelect value={d.condition} onChange={(v) => setD({ ...d, condition: v })} />
      {withDay && <Field label="Came back on"><Input type="date" value={d.on} max={today()} onChange={(_, x) => setD({ ...d, on: x.value })} /></Field>}
      <Field label="Note" hint="What is wrong with it, or what was done."><Input value={d.note} onChange={(_, x) => setD({ ...d, note: x.value })} maxLength={200} /></Field>
    </FormDialog>
  )
}

function DisposeDialog({ asset, onClose, onSaved }: { asset: AssetFull; onClose: () => void; onSaved: () => void }) {
  const [d, setD] = useState({ how: 'scrapped', reason: '', amount: '', on: today() })
  return (
    <FormDialog open danger title={`Let go of ${asset.name}`} submit="Let it go" onClose={onClose}
      onSubmit={async () => {
        await post(`/api/property/${asset.id}/dispose`, { how: d.how, reason: d.reason, on: d.on, amount_minor: d.how === 'sold' ? toMinor(d.amount) : null })
        onSaved()
      }}>
      <p style={{ marginTop: 0 }}>It stays on the register as it was, marked let go. This cannot be undone.</p>
      <Field label="How it went"><Select value={d.how} onChange={(_, x) => setD({ ...d, how: x.value })}>
        {Object.entries(asset.disposals).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select></Field>
      {d.how === 'sold' && <Field label={`Sold for (${asset.currency})`} required><Input inputMode="decimal" value={d.amount} onChange={(_, x) => setD({ ...d, amount: x.value })} /></Field>}
      <Field label="On"><Input type="date" value={d.on} max={today()} onChange={(_, x) => setD({ ...d, on: x.value })} /></Field>
      <Field label="Why, or what happened" required><Textarea value={d.reason} onChange={(_, x) => setD({ ...d, reason: x.value })} maxLength={255} /></Field>
    </FormDialog>
  )
}

/** One item: its details, what can be done with it, its loans and its history. */
export function PropertyDetail({ id }: { id: string }) {
  const ui = useUi()
  const [tick, setTick] = useState(0)
  const { data: a, error: loadError } = useLoad(() => get<AssetFull>(`/api/property/${id}`), [id, tick])
  const [dialog, setDialog] = useState<null | 'edit' | 'lend' | 'back' | 'repair' | 'repaired' | 'condition' | 'dispose'>(null)
  const [error, setError] = useState<unknown>(null)
  const refresh = useCallback(() => setTick((x) => x + 1), [])
  const label = a ? `${a.number} ${a.name}` : ''
  useEffect(() => {
    if (!label) return
    document.title = `${label} · ${document.title.split(' · ').pop()}`
    rememberPage(`/property/${id}`, label)
  }, [label, id])
  if (loadError) return <div className={ui.page}><ErrorBar error={loadError} /></div>
  if (!a) return <Loading />
  const held = a.status !== 'disposed'
  const send = async (path: string, body: object) => { setError(null); try { await post(path, body); refresh() } catch (e) { setError(e) } }
  const loanColumns: Column<Loan>[] = [
    { key: 'who', label: 'Lent to', render: (l) => <>{l.borrower}{l.phone && <div style={{ fontSize: 12 }}>{l.phone}</div>}</> },
    { key: 'out', label: 'Out', render: (l) => day(l.out_on) },
    { key: 'due', label: 'Due back', render: (l) => (l.due_on ? <>{day(l.due_on)}{l.late && <> <Badge appearance="tint" color="danger">Late</Badge></>}</> : '') },
    { key: 'back', label: 'Back', render: (l) => (l.returned_on ? <>{day(l.returned_on)}{l.returned_condition && <div style={{ fontSize: 12 }}>{CONDITION[l.returned_condition].label}</div>}</> : 'Still out') },
    { key: 'note', label: 'Note', render: (l) => l.note ?? '' },
  ]
  return (
    <div className={ui.page}>
      <div><Button appearance="transparent" icon={<ArrowLeftRegular />} onClick={() => go('/property')}>Property register</Button></div>
      <PageHeader title={a.name} intro={[a.number, a.kinds[a.kind] ?? a.kind, a.unit.name, a.department?.name].filter(Boolean).join(' · ')}
        actions={(
          <div className={ui.row}>
            {held && a.can.manage && a.status === 'in_use' && <Button appearance="primary" onClick={() => setDialog('lend')}>Lend it</Button>}
            {held && a.can.manage && a.status === 'on_loan' && <Button appearance="primary" onClick={() => setDialog('back')}>It came back</Button>}
            {held && a.can.manage && a.status === 'in_use' && <Button onClick={() => setDialog('repair')}>Send for repair</Button>}
            {held && a.can.manage && a.status === 'in_repair' && <Button appearance="primary" onClick={() => setDialog('repaired')}>Back from repair</Button>}
            {held && a.can.report && a.status !== 'on_loan' && <Button onClick={() => setDialog('condition')}>Say how it is</Button>}
            {held && a.can.manage && <Button onClick={() => setDialog('edit')}>Change</Button>}
            {held && a.can.manage && a.status !== 'on_loan' && <Button appearance="subtle" onClick={() => setDialog('dispose')}>Let it go</Button>}
          </div>
        )} />
      <ErrorBar error={error} />
      <div className={ui.row}>
        <Badge appearance="tint" color={STATUS[a.status].color}>{STATUS[a.status].label}</Badge>
        <Badge appearance="tint" color={CONDITION[a.condition].color}>Condition: {CONDITION[a.condition].label}</Badge>
        {a.loan?.late && <Badge appearance="tint" color="danger">Past the day it was due back</Badge>}
      </div>

      <Card title="About it">
        <dl className={ui.facts}>
          <div><dt className={ui.muted}>Kept by</dt><dd>{a.keeper?.name ?? 'Nobody in particular'}</dd></div>
          {a.location && <div><dt className={ui.muted}>Kept at</dt><dd>{a.location}</dd></div>}
          {a.serial_no && <div><dt className={ui.muted}>Serial or registration</dt><dd>{a.serial_no}</dd></div>}
          {a.bought_on && <div><dt className={ui.muted}>Bought</dt><dd>{day(a.bought_on)}</dd></div>}
          {a.cost_minor !== null && <div><dt className={ui.muted}>Cost</dt><dd>{money(a.cost_minor, a.currency)}</dd></div>}
          {a.supplier && <div><dt className={ui.muted}>From</dt><dd>{a.supplier}</dd></div>}
          {a.loan && <div><dt className={ui.muted}>Lent to</dt><dd>{a.loan.borrower}{a.loan.due_on ? `, due back ${day(a.loan.due_on)}` : ''}</dd></div>}
          {a.disposed_on && <div><dt className={ui.muted}>Let go</dt><dd>{a.disposals[a.disposed_how ?? ''] ?? a.disposed_how} on {day(a.disposed_on)}
            {a.disposed_for_minor !== null ? ` for ${money(a.disposed_for_minor, a.currency)}` : ''}</dd></div>}
          {a.disposed_reason && <div><dt className={ui.muted}>Why</dt><dd>{a.disposed_reason}</dd></div>}
        </dl>
        {a.description && <p style={{ whiteSpace: 'pre-wrap', marginBottom: 0 }}>{a.description}</p>}
      </Card>

      <Card title={`Loans (${a.loans.length})`}>
        <DataTable label="Loans" columns={loanColumns} rows={a.loans} minWidth={560} empty="Never lent out." />
      </Card>

      <Card title="History">
        {a.history.length === 0 ? <p className={ui.muted}>Nothing yet.</p> : (
          <ul style={{ listStyle: 'none', padding: 0, margin: 0, display: 'grid', gap: 8 }}>
            {a.history.map((h, i) => (
              <li key={i}><span className={ui.muted}>{new Date(h.at).toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })}
                {h.by ? ` · ${h.by}` : ''}</span><div>{h.note}</div></li>
            ))}
          </ul>
        )}
      </Card>

      {dialog === 'edit' && <AssetDialog asset={a} onClose={() => setDialog(null)} onSaved={refresh} />}
      {dialog === 'lend' && <LendDialog asset={a} onClose={() => setDialog(null)} onSaved={refresh} />}
      {dialog === 'back' && <ConditionDialog title={`${a.name} came back`} submit="Record it" path={`/api/property/${id}/back`} start={a.condition} withDay
        onClose={() => setDialog(null)} onSaved={refresh} />}
      {dialog === 'repaired' && <ConditionDialog title={`${a.name} is back from repair`} submit="Record it" path={`/api/property/${id}/repaired`} start="good"
        onClose={() => setDialog(null)} onSaved={refresh} />}
      {dialog === 'condition' && <ConditionDialog title={`How is ${a.name}?`} submit="Save" path={`/api/property/${id}/condition`} start={a.condition}
        onClose={() => setDialog(null)} onSaved={refresh} />}
      {dialog === 'repair' && <RepairDialog name={a.name} onClose={() => setDialog(null)} onSend={(note) => send(`/api/property/${id}/repair`, { note: note || null })} />}
      {dialog === 'dispose' && <DisposeDialog asset={a} onClose={() => setDialog(null)} onSaved={refresh} />}
    </div>
  )
}

function RepairDialog({ name, onClose, onSend }: { name: string; onClose: () => void; onSend: (note: string) => Promise<void> }) {
  const [note, setNote] = useState('')
  return (
    <FormDialog open title={`Send ${name} for repair`} submit="Send it" onClose={onClose} onSubmit={() => onSend(note)}>
      <Field label="What is wrong, and who is repairing it"><Input value={note} onChange={(_, x) => setNote(x.value)} maxLength={200} /></Field>
    </FormDialog>
  )
}

/** Items lent out across the person's places: who has them and when they are due back. */
export function LoansPage() {
  const ui = useUi()
  const query = useQuery()
  const [tab, setTab] = useState(query.get('status') === 'late' ? 'late' : 'out')
  const { data, loading, error } = useLoad(() => get<{ rows: Loan[] }>(`/api/property/loans?status=${tab}`), [tab])
  const columns: Column<Loan>[] = [
    { key: 'item', label: 'Item', render: (l) => l.asset && <>
      <a href={`/app/property/${l.asset.id}`} onClick={(e) => { e.preventDefault(); go(`/property/${l.asset!.id}`) }}>{l.asset.name}</a>
      <div style={{ fontSize: 12 }}>{l.asset.number}{l.asset.place ? ` · ${l.asset.place}` : ''}</div></> },
    { key: 'who', label: 'Lent to', render: (l) => <>{l.borrower}{l.phone && <div style={{ fontSize: 12 }}>{l.phone}</div>}</> },
    { key: 'out', label: 'Out', render: (l) => day(l.out_on) },
    { key: 'due', label: 'Due back', render: (l) => (l.due_on ? <>{day(l.due_on)}{l.late && <> <Badge appearance="tint" color="danger">Late</Badge></>}</> : '') },
    { key: 'back', label: 'Back', render: (l) => (l.returned_on ? day(l.returned_on) : 'Still out') },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Lent out" intro="Church property lent to members and others, and when each item is due back." />
      <ErrorBar error={error} />
      <TabList selectedValue={tab} onTabSelect={(_, d) => setTab(String(d.value))}>
        <Tab value="out">Still out</Tab><Tab value="late">Past the day due back</Tab><Tab value="all">Every loan</Tab>
      </TabList>
      <ListBar name="lent" total={data?.rows.length ?? null} exportList="lent" exportQuery={`status=${tab}`} />
      <div className={ui.card}>
        <DataTable label="Lent out" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={640}
          empty={tab === 'out' ? 'Nothing is lent out.' : tab === 'late' ? 'Nothing is late.' : 'Nothing has been lent yet.'} />
      </div>
    </div>
  )
}
