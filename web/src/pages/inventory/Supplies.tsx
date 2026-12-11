import { Badge, Button, Checkbox, Field, Input, Select, Tab, TabList } from '@fluentui/react-components'
import { AddRegular, ArrowLeftRegular } from '@fluentui/react-icons'
import { Card, DataTable, rememberPage, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useCallback, useEffect, useState } from 'react'
import { get, patch, post } from '../../api'
import { ErrorBar, FormDialog, ListBar, Loading, PageHeader, ReasonDialog, matches, useUi } from '../../components/ui'
import { clearQuery, go, useQuery } from '../../router'
import { day } from '../care/Care'
import { money } from '../events/Events'
import { checkLink, linkBody, MoneyLink, noLink, type MoneyOptions } from './MoneyLink'

type Named = { id: string; name: string }
type Supply = {
  id: string; name: string; measure: string; location: string | null; low_at: number | null; note: string | null; is_active: boolean
  unit: Named; department: Named | null; on_hand: number; value_minor: number; unit_cost_minor: number | null; low: boolean
}
type Move = {
  id: string; kind: 'received' | 'used' | 'counted' | 'sent' | 'arrived' | 'reversal'; quantity: number; value_minor: number; in_accounts: boolean; paired: boolean; on: string; cost_minor: number | null; currency: string | null
  party: string | null; reference: string | null; note: string | null; by: string | null; reverses_id: string | null; reversed: boolean; can_reverse: boolean
}
type SupplyFull = Supply & { moves: Move[]; kinds: Record<string, string>; currency: string; can: { manage: boolean }; money: MoneyOptions | null }
type Places = { places: { unit_id: string; name: string; department_id: string | null; department: string | null }[] }

const today = () => new Date().toISOString().slice(0, 10)
const toMinor = (s: string) => (s.trim() ? Math.round(Number(s.replace(/,/g, '')) * 100) : null)
const signed = (n: number) => (n > 0 ? `+${n}` : String(n))

/** Supplies at the person's places and how many of each are left. */
export function SuppliesPage() {
  const ui = useUi()
  const query = useQuery()
  const [tab, setTab] = useState(query.get('low') ? 'low' : 'all')
  const [q, setQ] = useState('')
  const [adding, setAdding] = useState(false)
  useEffect(() => { if (query.get('new')) { setAdding(true); clearQuery() } }, [query])
  const { data, loading, error } = useLoad(() => get<{ rows: Supply[]; value_minor: number; currency: string; can_add: boolean }>(`/api/supplies${tab === 'low' ? '?low=1' : ''}`), [tab])
  const rows = (data?.rows ?? []).filter((s) => matches(q, s.name, s.location, s.unit.name, s.department?.name))
  const columns: Column<Supply>[] = [
    { key: 'name', label: 'Supply', render: (s) => <>
      <a href={`/app/supplies/${s.id}`} onClick={(e) => { e.preventDefault(); go(`/supplies/${s.id}`) }}>{s.name}</a>
      {s.location && <div style={{ fontSize: 12 }}>{s.location}</div>}</> },
    { key: 'place', label: 'Place', render: (s) => <>{s.unit.name}{s.department && <div style={{ fontSize: 12 }}>{s.department.name}</div>}</> },
    { key: 'on_hand', label: 'On hand', render: (s) => <>{s.on_hand} {s.measure}{s.low && <> <Badge appearance="tint" color="warning">Running low</Badge></>}</> },
    { key: 'value', label: 'Value', render: (s) => (data && s.value_minor > 0 ? <>{money(s.value_minor, data.currency)}
      {s.unit_cost_minor !== null && <div style={{ fontSize: 12 }}>{money(s.unit_cost_minor, data.currency)} each, on average</div>}</> : '') },
    { key: 'low_at', label: 'Warn at', render: (s) => (s.low_at !== null ? `${s.low_at} ${s.measure}` : '') },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Supplies" intro="Communion cups, envelopes, cleaning things and other supplies: what came in, what was used, and how many are left."
        actions={data?.can_add && <Button appearance="primary" icon={<AddRegular />} onClick={() => setAdding(true)}>Add a supply</Button>} />
      <ErrorBar error={error} />
      <TabList selectedValue={tab} onTabSelect={(_, d) => setTab(String(d.value))}>
        <Tab value="all">All</Tab><Tab value="low">Running low</Tab>
      </TabList>
      <ListBar q={q} onQ={setQ} label="Find a supply or place" name="supplies" total={rows.length} exportList="supplies" exportQuery={tab === 'low' ? 'low=1' : ''} />
      {data && data.value_minor > 0 && tab === 'all' && !q && <p className={ui.muted} style={{ margin: 0 }}>What these are worth, at what they cost: {money(data.value_minor, data.currency)}</p>}
      <div className={ui.card}>
        <DataTable label="Supplies" columns={columns} rows={rows} loading={loading} minWidth={560}
          empty={q ? 'No supply matches.' : tab === 'low' ? 'Nothing is running low.' : 'No supplies yet.'} />
      </div>
      {adding && <SupplyDialog onClose={() => setAdding(false)} onSaved={(id) => go(`/supplies/${id}`)} />}
    </div>
  )
}

/** Add a supply, or change one (when `supply` is given). */
function SupplyDialog({ supply, onClose, onSaved }: { supply?: SupplyFull; onClose: () => void; onSaved: (id: string) => void }) {
  const [o, setO] = useState<Places | null>(null)
  const [failed, setFailed] = useState<unknown>(null)
  const [d, setD] = useState({ place: '', name: supply?.name ?? '', measure: supply?.measure ?? '', location: supply?.location ?? '',
    low_at: supply?.low_at != null ? String(supply.low_at) : '', note: supply?.note ?? '' })
  const [kept, setKept] = useState(supply?.is_active ?? true)
  useEffect(() => {
    if (supply) return
    void get<Places>('/api/supplies/options').then((x) => { setO(x); setD((v) => ({ ...v, place: v.place || (x.places[0] ? `${x.places[0].unit_id}|${x.places[0].department_id ?? ''}` : '') })) })
      .catch(setFailed)
  }, [supply])
  const set = (k: keyof typeof d) => (_: unknown, x: { value: string }) => setD({ ...d, [k]: x.value })
  return (
    <FormDialog open title={supply ? `Change ${supply.name}` : 'Add a supply'} submit={supply ? 'Save' : 'Add it'} onClose={onClose}
      onSubmit={async () => {
        const low = d.low_at.trim() ? Number(d.low_at) : null
        if (low !== null && (!Number.isInteger(low) || low < 0)) throw new Error('Warn at a whole number, or leave it empty.')
        const body = { name: d.name, measure: d.measure, location: d.location || null, low_at: low, note: d.note || null }
        if (supply) { await patch(`/api/supplies/${supply.id}`, { ...body, is_active: kept }); onSaved(supply.id); return }
        const [unit_id, department_id] = d.place.split('|')
        const r = await post<{ id: string }>('/api/supplies', { ...body, unit_id, department_id: department_id || null })
        onSaved(r.id)
      }}>
      <ErrorBar error={failed} />
      {!supply && <Field label="At" required>
        <Select value={d.place} onChange={set('place')}>
          {(o?.places ?? []).map((p) => <option key={`${p.unit_id}|${p.department_id ?? ''}`} value={`${p.unit_id}|${p.department_id ?? ''}`}>{p.name}{p.department ? ` · ${p.department}` : ''}</option>)}
        </Select>
      </Field>}
      <Field label="Supply" required hint="Such as Communion cups, Offering envelopes, Toilet rolls."><Input value={d.name} onChange={set('name')} maxLength={150} /></Field>
      <Field label="Counted in" required hint="Packs, bottles, pieces, cartons: what you count when you check the shelf."><Input value={d.measure} onChange={set('measure')} maxLength={30} /></Field>
      <Field label="Kept at"><Input value={d.location} onChange={set('location')} maxLength={120} /></Field>
      <Field label="Warn when down to" hint="It shows as running low, and on the to-do list, at this number or below."><Input inputMode="numeric" value={d.low_at} onChange={set('low_at')} /></Field>
      <Field label="Note"><Input value={d.note} onChange={set('note')} maxLength={255} /></Field>
      {supply && <Checkbox checked={kept} onChange={(_, x) => setKept(x.checked === true)} label="Still kept (untick when the church no longer keeps it; its history stays)" />}
    </FormDialog>
  )
}

/** Record what came in, what was used, or what a count found. */
function MoveDialog({ supply, kind, onClose, onSaved }: { supply: SupplyFull; kind: 'received' | 'used' | 'counted'; onClose: () => void; onSaved: () => void }) {
  const ui = useUi()
  const [d, setD] = useState({ quantity: '', on: today(), cost: '', party: '', reference: '', note: '' })
  const [link, setLink] = useState(noLink)
  const title = kind === 'received' ? `${supply.name} received` : kind === 'used' ? `${supply.name} used` : `Count ${supply.name}`
  return (
    <FormDialog open title={title} submit="Record it" onClose={onClose}
      onSubmit={async () => {
        const n = Number(d.quantity)
        if (!d.quantity.trim() || !Number.isInteger(n) || n < 0) throw new Error('Give how many, in whole numbers.')
        const cost = kind === 'received' ? toMinor(d.cost) : null
        if (cost !== null && (Number.isNaN(cost) || cost < 0)) throw new Error('The cost is an amount, such as 240.')
        checkLink(link)
        if (link.on && !cost) throw new Error('Give the cost to record it as an expense.')
        await post(`/api/supplies/${supply.id}/moves`, { kind, quantity: n, on: d.on, cost_minor: cost, party: d.party || null, reference: d.reference || null, note: d.note || null,
          ...linkBody(kind === 'received' ? link : noLink) })
        onSaved()
      }}>
      {kind === 'counted' && <p style={{ marginTop: 0 }}>The record says {supply.on_hand} {supply.measure}. Give what is on the shelf; the difference is recorded.</p>}
      {kind === 'used' && <p className={ui.muted} style={{ marginTop: 0 }}>{supply.on_hand} {supply.measure} on hand.</p>}
      <div className={ui.row}>
        <Field label={kind === 'counted' ? `Found (${supply.measure})` : `How many (${supply.measure})`} required>
          <Input inputMode="numeric" value={d.quantity} onChange={(_, x) => setD({ ...d, quantity: x.value })} style={{ maxWidth: '8rem' }} /></Field>
        <Field label="On"><Input type="date" value={d.on} max={today()} onChange={(_, x) => setD({ ...d, on: x.value })} /></Field>
      </div>
      {kind === 'received' && <div className={ui.row}>
        <Field label="From" hint="The shop, or who gave it."><Input value={d.party} onChange={(_, x) => setD({ ...d, party: x.value })} maxLength={120} /></Field>
        <Field label="Cost, all of it" hint="Leave empty for a gift."><Input inputMode="decimal" value={d.cost} onChange={(_, x) => setD({ ...d, cost: x.value })} style={{ maxWidth: '10rem' }} /></Field>
      </div>}
      {kind === 'received' && <Field label="Receipt or invoice number"><Input value={d.reference} onChange={(_, x) => setD({ ...d, reference: x.value })} maxLength={60} /></Field>}
      {kind === 'received' && <MoneyLink money={supply.money} kind="expense" value={link} onChange={setLink} />}
      {kind === 'used' && <Field label="For, or by whom" hint="First Sunday communion, the cleaners, the youth camp."><Input value={d.party} onChange={(_, x) => setD({ ...d, party: x.value })} maxLength={120} /></Field>}
      <Field label={kind === 'counted' ? 'Why it differs, if it does' : 'Note'}><Input value={d.note} onChange={(_, x) => setD({ ...d, note: x.value })} maxLength={255} /></Field>
    </FormDialog>
  )
}

/** Supplies sent to another place: out here, in there, at what they cost on average. */
function SendDialog({ supply, onClose, onSaved }: { supply: SupplyFull; onClose: () => void; onSaved: () => void }) {
  const ui = useUi()
  const [places, setPlaces] = useState<Places['places']>([])
  const [failed, setFailed] = useState<unknown>(null)
  const [d, setD] = useState({ place: '', quantity: '', on: today(), note: '' })
  useEffect(() => {
    void get<Places>('/api/supplies/options').then((x) => {
      const others = x.places.filter((p) => p.unit_id !== supply.unit.id)
      setPlaces(others)
      setD((v) => ({ ...v, place: v.place || (others[0] ? `${others[0].unit_id}|${others[0].department_id ?? ''}` : '') }))
    }).catch(setFailed)
  }, [supply.unit.id])
  return (
    <FormDialog open title={`Send ${supply.name} to another place`} submit="Send it" onClose={onClose}
      onSubmit={async () => {
        const n = Number(d.quantity)
        if (!d.quantity.trim() || !Number.isInteger(n) || n < 1) throw new Error('Give how many, in whole numbers.')
        if (!d.place) throw new Error('Choose where it goes.')
        const [unit_id, department_id] = d.place.split('|')
        await post(`/api/supplies/${supply.id}/send`, { unit_id, department_id: department_id || null, quantity: n, on: d.on, note: d.note || null })
        onSaved()
      }}>
      <ErrorBar error={failed} />
      <p className={ui.muted} style={{ marginTop: 0 }}>{supply.on_hand} {supply.measure} on hand. There it goes on the supply of the same name, or a new one.</p>
      <Field label="To" required>
        <Select value={d.place} onChange={(_, x) => setD({ ...d, place: x.value })}>
          {places.map((p) => <option key={`${p.unit_id}|${p.department_id ?? ''}`} value={`${p.unit_id}|${p.department_id ?? ''}`}>{p.name}{p.department ? ` · ${p.department}` : ''}</option>)}
        </Select>
      </Field>
      <div className={ui.row}>
        <Field label={`How many (${supply.measure})`} required><Input inputMode="numeric" value={d.quantity} onChange={(_, x) => setD({ ...d, quantity: x.value })} style={{ maxWidth: '8rem' }} /></Field>
        <Field label="On"><Input type="date" value={d.on} max={today()} onChange={(_, x) => setD({ ...d, on: x.value })} /></Field>
      </div>
      <Field label="Note"><Input value={d.note} onChange={(_, x) => setD({ ...d, note: x.value })} maxLength={255} /></Field>
    </FormDialog>
  )
}

/** One supply: how many are left, and every move in and out. */
export function SupplyDetail({ id }: { id: string }) {
  const ui = useUi()
  const [tick, setTick] = useState(0)
  const { data: s, error } = useLoad(() => get<SupplyFull>(`/api/supplies/${id}`), [id, tick])
  const [dialog, setDialog] = useState<null | 'edit' | 'received' | 'used' | 'counted' | 'send'>(null)
  const [reversing, setReversing] = useState<Move | null>(null)
  const refresh = useCallback(() => setTick((x) => x + 1), [])
  useEffect(() => {
    if (!s) return
    document.title = `${s.name} · ${document.title.split(' · ').pop()}`
    rememberPage(`/supplies/${id}`, s.name)
  }, [s, id])
  if (error) return <div className={ui.page}><ErrorBar error={error} /></div>
  if (!s) return <Loading />
  const open = s.can.manage && s.is_active
  const columns: Column<Move>[] = [
    { key: 'on', label: 'Date', render: (m) => day(m.on) },
    { key: 'what', label: 'What', render: (m) => <>{s.kinds[m.kind] ?? m.kind}{m.reverses_id && <> <Badge appearance="tint" color="warning">Undoes an earlier move</Badge></>}
      {m.reversed && <> <Badge appearance="tint" color="subtle">Reversed</Badge></>}
      {(m.party || m.reference) && <div className={ui.muted}>{[m.party, m.reference].filter(Boolean).join(' · ')}</div>}
      {m.note && <div className={ui.muted}>{m.note}</div>}
      {m.in_accounts && <Badge appearance="tint" color="informative">In the accounts</Badge>}</> },
    { key: 'qty', label: s.measure, render: (m) => <span style={{ color: m.quantity < 0 ? 'var(--colorPaletteRedForeground1)' : undefined }}>{signed(m.quantity)}</span> },
    { key: 'cost', label: 'Cost', render: (m) => (m.cost_minor !== null && m.currency ? money(m.cost_minor, m.currency) : '') },
    { key: 'value', label: 'Value', render: (m) => (m.value_minor !== 0 ? `${m.value_minor > 0 ? '+' : '−'}${money(Math.abs(m.value_minor), s.currency)}` : '') },
    { key: 'by', label: 'By', render: (m) => m.by ?? '' },
    { key: 'act', label: '', render: (m) => m.can_reverse && <Button size="small" appearance="subtle" onClick={() => setReversing(m)}>Reverse…</Button> },
  ]
  return (
    <div className={ui.page}>
      <div><Button appearance="transparent" icon={<ArrowLeftRegular />} onClick={() => go('/supplies')}>Supplies</Button></div>
      <PageHeader title={s.name} intro={[s.unit.name, s.department?.name, s.location].filter(Boolean).join(' · ')}
        actions={s.can.manage && (
          <div className={ui.row}>
            {open && <Button appearance="primary" onClick={() => setDialog('received')}>Received</Button>}
            {open && <Button onClick={() => setDialog('used')} disabled={s.on_hand === 0}>Used</Button>}
            {open && <Button onClick={() => setDialog('counted')}>Count</Button>}
            {open && <Button onClick={() => setDialog('send')} disabled={s.on_hand === 0}>Send elsewhere</Button>}
            <Button appearance="subtle" onClick={() => setDialog('edit')}>Change</Button>
          </div>
        )} />
      <div className={ui.row}>
        <span style={{ fontSize: 28, fontWeight: 600 }}>{s.on_hand}</span><span>{s.measure} on hand</span>
        {s.low && <Badge appearance="tint" color="warning">Running low</Badge>}
        {!s.is_active && <Badge appearance="tint" color="subtle">No longer kept</Badge>}
        {s.low_at !== null && <span className={ui.muted}>Warns at {s.low_at}</span>}
        {s.value_minor > 0 && <span className={ui.muted}>Worth {money(s.value_minor, s.currency)}{s.unit_cost_minor !== null ? ` (${money(s.unit_cost_minor, s.currency)} each, on average)` : ''}</span>}
      </div>
      {s.note && <p className={ui.muted} style={{ margin: 0 }}>{s.note}</p>}
      <Card title="Moves">
        <DataTable label="Moves" columns={columns} rows={s.moves} minWidth={620} empty="Nothing recorded yet." />
      </Card>
      {dialog === 'edit' && <SupplyDialog supply={s} onClose={() => setDialog(null)} onSaved={refresh} />}
      {dialog === 'send' && <SendDialog supply={s} onClose={() => setDialog(null)} onSaved={refresh} />}
      {(dialog === 'received' || dialog === 'used' || dialog === 'counted') && <MoveDialog supply={s} kind={dialog} onClose={() => setDialog(null)} onSaved={refresh} />}
      {reversing && <ReasonDialog open title="Reverse this move" what="Why is it reversed?" submit="Reverse it" onClose={() => setReversing(null)}
        onSubmit={async (reason) => { await post(`/api/supply-moves/${reversing.id}/reverse`, { reason }); refresh() }} />}
    </div>
  )
}
