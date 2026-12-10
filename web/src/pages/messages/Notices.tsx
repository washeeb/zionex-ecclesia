import { Badge, Button, Checkbox, Field, Input, Select, Tab, TabList, Textarea } from '@fluentui/react-components'
import { AddRegular, PrintRegular } from '@fluentui/react-icons'
import { DataTable, Pager, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useEffect, useState } from 'react'
import { get, patch, post } from '../../api'
import { printSheet } from '../../components/sheet'
import { ErrorBar, FormDialog, ListBar, PageHeader, ReasonDialog, useUi } from '../../components/ui'
import { clearQuery, go, useQuery } from '../../router'
import type { Named } from './types'

type Notice = { id: string; title: string; body: string; starts_on: string; ends_on: string | null; pinned: boolean; status: 'draft' | 'published' | 'withdrawn'
  unit: Named; by: string | null; can_manage?: boolean }

const day = (d: string) => new Date(`${d}T12:00:00`).toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })
const dates = (n: Notice) => (n.ends_on ? `${day(n.starts_on)} to ${day(n.ends_on)}` : `From ${day(n.starts_on)}`)

/** Notices at the person's places and the places above them: what shows now, what is coming, past ones and drafts. */
export function NoticesPage() {
  const ui = useUi()
  const query = useQuery()
  const [tab, setTab] = useState('now')
  const [q, setQ] = useState('')
  const [page, setPage] = useState(1)
  const [per, setPer] = useState(50)
  const [tick, setTick] = useState(0)
  const [open, setOpen] = useState<Notice | 'new' | null>(null)
  const [printing, setPrinting] = useState(false)
  useEffect(() => { if (query.get('new')) { setOpen('new'); clearQuery() } }, [query])
  const params = new URLSearchParams({ when: tab, ...(q ? { q } : {}), page: String(page), per_page: String(per) })
  const { data, loading, error } = useLoad(() => get<{ rows: Notice[]; total: number; can_write: boolean }>(`/api/announcements?${params}`), [params.toString(), tick])
  const columns: Column<Notice>[] = [
    { key: 'title', label: 'Notice', render: (n) => (
      <><Button appearance="transparent" style={{ padding: 0, minWidth: 0 }} onClick={() => setOpen(n)}>{n.title}</Button>{n.pinned && <> <Badge appearance="tint">Pinned</Badge></>}</>) },
    { key: 'place', label: 'Place', render: (n) => n.unit.name },
    { key: 'when', label: 'Shows', render: (n) => dates(n) },
    { key: 'by', label: 'By', render: (n) => n.by ?? '' },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Notices" intro="Announcements at a place, shown there and at the places under it, for reading out, printing, or sending as a message."
        actions={<div className={ui.row}>
          <Button icon={<PrintRegular />} onClick={() => setPrinting(true)}>Print the notices</Button>
          {data?.can_write && <Button appearance="primary" icon={<AddRegular />} onClick={() => setOpen('new')}>Put up a notice</Button>}
        </div>} />
      <ErrorBar error={error} />
      <TabList selectedValue={tab} onTabSelect={(_, d) => { setTab(String(d.value)); setPage(1) }}>
        <Tab value="now">Showing now</Tab><Tab value="coming">Coming</Tab><Tab value="past">Past</Tab>{data?.can_write && <Tab value="drafts">Drafts</Tab>}
      </TabList>
      <ListBar q={q} onQ={(v) => { setQ(v); setPage(1) }} label="Find a notice" name="notices" total={data?.total ?? null} />
      <div className={ui.card}>
        <DataTable label="Notices" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={640} empty={q ? 'No notice matches.' : 'No notices here.'} />
        {data && data.total > 0 && <Pager page={page} per={per} total={data.total} options={[25, 50, 100]} onPage={setPage} onPer={(n) => { setPer(n); setPage(1) }} />}
      </div>
      {open && <NoticeDialog notice={open === 'new' ? null : open} onClose={() => setOpen(null)} onSaved={() => setTick((x) => x + 1)} />}
      {printing && <PrintDialog onClose={() => setPrinting(false)} />}
    </div>
  )
}

function NoticeDialog({ notice, onClose, onSaved }: { notice: Notice | null; onClose: () => void; onSaved: () => void }) {
  const ui = useUi()
  const [places, setPlaces] = useState<Named[]>([])
  const [withdrawing, setWithdrawing] = useState(false)
  const [failed, setFailed] = useState<unknown>(null)
  const [d, setD] = useState({ unit_id: notice?.unit.id ?? '', title: notice?.title ?? '', body: notice?.body ?? '', starts_on: notice?.starts_on ?? new Date().toISOString().slice(0, 10),
    ends_on: notice?.ends_on ?? '', pinned: notice?.pinned ?? false, publish: true })
  const editable = !notice || (notice.can_manage && notice.status !== 'withdrawn')
  useEffect(() => {
    if (!editable) return
    void get<{ places: Named[] }>('/api/announcements/options').then((o) => { setPlaces(o.places); setD((x) => ({ ...x, unit_id: x.unit_id || (o.places[0]?.id ?? '') })) })
  }, [editable])
  if (!editable) {
    return (
      <FormDialog open title={notice!.title} submit="Close" cancel={false} onClose={onClose} onSubmit={async () => undefined}>
        <span className={ui.muted}>{notice!.unit.name} · {dates(notice!)}</span>
        <p style={{ whiteSpace: 'pre-wrap', margin: 0 }}>{notice!.body}</p>
      </FormDialog>
    )
  }
  const payload = { ...d, ends_on: d.ends_on || null }
  return (
    <>
      <FormDialog open={!withdrawing} title={notice ? notice.title : 'Put up a notice'} submit={notice ? 'Save' : d.publish ? 'Put it up' : 'Keep as a draft'} onClose={onClose}
        onSubmit={async () => { if (notice) await patch(`/api/announcements/${notice.id}`, payload); else await post('/api/announcements', payload); onSaved() }}>
        {places.length > 1 && <Field label="At"><Select value={d.unit_id} onChange={(_, x) => setD({ ...d, unit_id: x.value })}>{places.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</Select></Field>}
        <Field label="Title" required><Input value={d.title} onChange={(_, x) => setD({ ...d, title: x.value })} maxLength={150} /></Field>
        <Field label="What it says" required><Textarea value={d.body} onChange={(_, x) => setD({ ...d, body: x.value })} rows={6} maxLength={5000} /></Field>
        <div className={ui.row}>
          <Field label="First day"><Input type="date" value={d.starts_on} onChange={(_, x) => setD({ ...d, starts_on: x.value })} /></Field>
          <Field label="Last day" hint="Empty: until taken down."><Input type="date" value={d.ends_on} onChange={(_, x) => setD({ ...d, ends_on: x.value })} /></Field>
        </div>
        <Checkbox label="Pin it to the top" checked={d.pinned} onChange={(_, x) => setD({ ...d, pinned: !!x.checked })} />
        {!notice && <Checkbox label="Put it up now (otherwise keep it as a draft)" checked={d.publish} onChange={(_, x) => setD({ ...d, publish: !!x.checked })} />}
        {notice && <ErrorBar error={failed} />}
        {notice && (
          <div className={ui.row}>
            {notice.status === 'draft' && <Button onClick={() => { setFailed(null); post(`/api/announcements/${notice.id}/publish`).then(() => { onSaved(); onClose() }).catch(setFailed) }}>Put it up</Button>}
            {notice.status === 'published' && <Button onClick={() => setWithdrawing(true)}>Take it down</Button>}
            {notice.status === 'published' && <Button onClick={() => go(`/messages/new?channel=sms&notice=${notice.id}`)}>Send as SMS</Button>}
            {notice.status === 'published' && <Button onClick={() => go(`/messages/new?channel=email&notice=${notice.id}`)}>Send as e-mail</Button>}
          </div>
        )}
      </FormDialog>
      {notice && <ReasonDialog open={withdrawing} title={`Take down ${notice.title}`} what="Why is it taken down?" submit="Take it down" onClose={onClose}
        onSubmit={async (reason) => { await post(`/api/announcements/${notice.id}/withdraw`, { reason }); onSaved() }} />}
    </>
  )
}

/** The notices showing at one place on one day, printed for reading out or the notice board. */
function PrintDialog({ onClose }: { onClose: () => void }) {
  const [places, setPlaces] = useState<Named[]>([])
  const [unit, setUnit] = useState('')
  const [on, setOn] = useState(new Date().toISOString().slice(0, 10))
  useEffect(() => {
    void get<{ places: Named[] }>('/api/messages/options').then((o) => { setPlaces(o.places); setUnit(o.places[0]?.id ?? '') })
      .catch(() => get<{ places: Named[] }>('/api/announcements/options').then((o) => { setPlaces(o.places); setUnit(o.places[0]?.id ?? '') }))
  }, [])
  return (
    <FormDialog open title="Print the notices" submit="Print" onClose={onClose}
      onSubmit={async () => {
        const s = await get<{ place: string; day: string; rows: Notice[] }>(`/api/announcements/sheet?unit_id=${unit}&day=${on}`)
        printSheet(`Notices: ${s.place}`, [day(s.day)], ['Notice', ''], s.rows.map((n) => [n.title, n.body]))
      }}>
      <Field label="For"><Select value={unit} onChange={(_, x) => setUnit(x.value)}>{places.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</Select></Field>
      <Field label="Showing on"><Input type="date" value={on} onChange={(_, x) => setOn(x.value)} /></Field>
    </FormDialog>
  )
}
