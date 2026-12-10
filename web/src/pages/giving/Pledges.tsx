import { Button, Field, Input, ProgressBar, Select, Tab, TabList } from '@fluentui/react-components'
import { AddRegular } from '@fluentui/react-icons'
import { DataTable, Pager, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useEffect, useState } from 'react'
import { get, post } from '../../api'
import { ErrorBar, FormDialog, ListBar, PageHeader, ReasonDialog, useUi } from '../../components/ui'
import { clearQuery, go, useQuery } from '../../router'
import { money } from '../events/Events'
import type { Named } from '../messages/types'
import { MemberPick, useGivingOptions } from './Gifts'
import { toMinor } from './types'

type PledgeRow = { id: string; member: Named; fund: Named; amount_minor: number; given_minor: number; currency: string; pledged_on: string; due_on: string | null
  note: string | null; status: 'open' | 'cancelled'; cancel_reason: string | null; can_manage: boolean }

const day = (d: string) => new Date(`${d}T12:00:00`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' })

/** Members' pledges to a fund, and how far each has come (gifts recorded against it). */
export function PledgesPage() {
  const ui = useUi()
  const query = useQuery()
  const { data: o } = useGivingOptions()
  const [tab, setTab] = useState<'open' | 'cancelled'>('open')
  const [q, setQ] = useState('')
  const [page, setPage] = useState(1)
  const [per, setPer] = useState(50)
  const [tick, setTick] = useState(0)
  const [adding, setAdding] = useState(false)
  const [cancelling, setCancelling] = useState<PledgeRow | null>(null)
  useEffect(() => { if (query.get('new')) { setAdding(true); clearQuery() } }, [query])
  const params = new URLSearchParams({ status: tab, ...(q ? { q } : {}), page: String(page), per_page: String(per) })
  const { data, loading, error } = useLoad(() => get<{ rows: PledgeRow[]; total: number }>(`/api/pledges?${params}`), [params.toString(), tick])
  const columns: Column<PledgeRow>[] = [
    { key: 'member', label: 'Member', render: (p) => <Button appearance="transparent" style={{ padding: 0, minWidth: 0 }} onClick={() => go(`/members/${p.member.id}`)}>{p.member.name}</Button> },
    { key: 'fund', label: 'Fund', render: (p) => p.fund.name },
    { key: 'amount', label: 'Pledged', render: (p) => money(p.amount_minor, p.currency) },
    { key: 'given', label: 'Given so far', render: (p) => (
      <div style={{ minWidth: '9rem' }}>{money(p.given_minor, p.currency)}
        <ProgressBar value={Math.min(1, p.given_minor / p.amount_minor)} thickness="large" color={p.given_minor >= p.amount_minor ? 'success' : 'brand'}
          aria-label={`${Math.round((100 * p.given_minor) / p.amount_minor)}% given`} /></div>) },
    { key: 'due', label: 'Due', render: (p) => (p.due_on ? day(p.due_on) : '') },
    { key: 'act', label: '', render: (p) => (p.status === 'open' && p.can_manage ? <Button size="small" onClick={() => setCancelling(p)}>Cancel…</Button> : p.cancel_reason ?? '') },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Pledges" intro="What members have promised to give to a fund, and how much has come in against it."
        actions={o && o.record_at.length > 0 && <Button appearance="primary" icon={<AddRegular />} onClick={() => setAdding(true)}>Take a pledge</Button>} />
      <ErrorBar error={error} />
      <TabList selectedValue={tab} onTabSelect={(_, d) => { setTab(d.value as typeof tab); setPage(1) }}><Tab value="open">Open</Tab><Tab value="cancelled">Cancelled</Tab></TabList>
      <ListBar q={q} onQ={(v) => { setQ(v); setPage(1) }} label="Find a member" name="pledges" total={data?.total ?? null} exportList="pledges" exportQuery={params.toString()} />
      <div className={ui.card}>
        <DataTable label="Pledges" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={720} empty="No pledges here." />
        {data && data.total > 0 && <Pager page={page} per={per} total={data.total} options={[25, 50, 100]} onPage={setPage} onPer={(n) => { setPer(n); setPage(1) }} />}
      </div>
      {adding && o && <TakePledge funds={o.funds.filter((f) => f.is_active)} currency={o.currency} onClose={() => setAdding(false)} onSaved={() => setTick((x) => x + 1)} />}
      {cancelling && <ReasonDialog open title={`Cancel ${cancelling.member.name}'s pledge`} what="Why is it cancelled?" submit="Cancel the pledge" onClose={() => setCancelling(null)}
        onSubmit={async (reason) => { await post(`/api/pledges/${cancelling.id}/cancel`, { reason }); setTick((x) => x + 1) }} />}
    </div>
  )
}

export function TakePledge({ funds, currency, member, onClose, onSaved }: { funds: Named[]; currency: string; member?: Named; onClose: () => void; onSaved: () => void }) {
  const ui = useUi()
  const [person, setPerson] = useState<Named | null>(member ?? null)
  const [d, setD] = useState({ fund_id: funds[0]?.id ?? '', amount: '', pledged_on: new Date().toISOString().slice(0, 10), due_on: '', note: '' })
  return (
    <FormDialog open title="Take a pledge" submit="Save the pledge" onClose={onClose}
      onSubmit={async () => {
        await post('/api/pledges', { member_id: person?.id ?? '', fund_id: d.fund_id, amount_minor: toMinor(d.amount), pledged_on: d.pledged_on, due_on: d.due_on || null, note: d.note || null })
        onSaved()
      }}>
      {member ? <span>From <strong>{member.name}</strong></span> : <MemberPick value={person} onChange={setPerson} />}
      <div className={ui.row}>
        <Field label="Fund"><Select value={d.fund_id} onChange={(_, x) => setD({ ...d, fund_id: x.value })}>{funds.map((f) => <option key={f.id} value={f.id}>{f.name}</option>)}</Select></Field>
        <Field label={`Amount (${currency})`} required><Input inputMode="decimal" value={d.amount} onChange={(_, x) => setD({ ...d, amount: x.value })} placeholder="0.00" style={{ maxWidth: '10rem' }} /></Field>
      </div>
      <div className={ui.row}>
        <Field label="Pledged on"><Input type="date" value={d.pledged_on} onChange={(_, x) => setD({ ...d, pledged_on: x.value })} /></Field>
        <Field label="Due by" hint="Empty: no date."><Input type="date" value={d.due_on} onChange={(_, x) => setD({ ...d, due_on: x.value })} /></Field>
      </div>
      <Field label="Note"><Input value={d.note} onChange={(_, x) => setD({ ...d, note: x.value })} maxLength={255} /></Field>
    </FormDialog>
  )
}
