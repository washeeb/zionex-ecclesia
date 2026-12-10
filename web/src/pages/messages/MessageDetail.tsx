import { Badge, Button, MessageBar, MessageBarBody, Tab, TabList } from '@fluentui/react-components'
import { Card, DataTable, Figures, Pager, rememberPage, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useEffect, useState } from 'react'
import { get, post } from '../../api'
import { ErrorBar, ListBar, Loading, PageHeader, ReasonDialog, useUi } from '../../components/ui'
import { go } from '../../router'
import { at, MessageStatusBadge } from './Messages'
import type { MessageFull, RecipientRow } from './types'

const STATUS: Record<RecipientRow['status'], [string, 'informative' | 'warning' | 'success' | 'danger' | 'subtle']> = {
  queued: ['Waiting', 'informative'], sent: ['Sent', 'informative'], delivered: ['Delivered', 'success'], failed: ['Not delivered', 'danger'], skipped: ['Not sent', 'subtle'],
}

/** One message: what it said, who it was for, and what became of it for each person. */
export function MessageDetail({ id }: { id: string }) {
  const ui = useUi()
  const [tick, setTick] = useState(0)
  const [cancelling, setCancelling] = useState(false)
  const [actionError, setActionError] = useState<unknown>(null)
  const { data: m, error } = useLoad(() => get<MessageFull>(`/api/messages/${id}`), [id, tick])
  useEffect(() => { if (m) rememberPage(`/messages/${id}`, m.subject ?? `${m.channel === 'sms' ? 'SMS' : 'E-mail'} of ${at(m.send_at)}`) }, [m, id])
  // While it goes out, the figures catch up by themselves.
  useEffect(() => {
    if (m?.status !== 'sending' && !(m?.status === 'scheduled' && new Date(m.send_at) <= new Date())) return
    const t = setTimeout(() => setTick((x) => x + 1), 4000)
    return () => clearTimeout(t)
  }, [m])
  if (error) return <div className={ui.page}><ErrorBar error={error} /></div>
  if (!m) return <Loading />
  const f = m.figures
  const retry = async () => {
    setActionError(null)
    try { await post(`/api/messages/${id}/retry`); setTick((x) => x + 1) } catch (e) { setActionError(e) }
  }
  return (
    <div className={ui.page}>
      <PageHeader title={m.subject ?? (m.channel === 'sms' ? 'SMS' : 'E-mail')} intro={`${m.channel === 'sms' ? 'SMS' : 'E-mail'} to ${m.audience}${m.by ? `, by ${m.by}` : ''}.`}
        actions={<div className={ui.row}>
          <MessageStatusBadge status={m.status} />
          {m.can.retry && <Button appearance="primary" onClick={() => void retry()}>Send the rest</Button>}
          {m.can.cancel && <Button onClick={() => setCancelling(true)}>Cancel it</Button>}
          <Button onClick={() => go(`/messages/new?channel=${m.channel}`)}>New {m.channel === 'sms' ? 'SMS' : 'e-mail'}</Button>
        </div>} />
      <ErrorBar error={actionError} />
      {m.status === 'scheduled' && <p style={{ margin: 0 }}>Goes {at(m.send_at)}. Who gets it is worked out then.</p>}
      {m.status === 'failed' && <MessageBar intent="error"><MessageBarBody>It stopped: {m.error} Those not reached yet get it when you press "Send the rest".</MessageBarBody></MessageBar>}
      {m.status === 'cancelled' && <p style={{ margin: 0 }}><strong>Cancelled:</strong> {m.cancel_reason}</p>}
      {m.status !== 'scheduled' && (
        <Figures items={[
          ...(f.queued ? [{ label: 'Waiting to go', value: f.queued, tone: 'warning' as const }] : []),
          { label: m.channel === 'sms' ? 'Sent' : 'Sent', value: f.sent + f.delivered + f.failed },
          ...(m.channel === 'sms' ? [{ label: 'Delivered', value: f.delivered }] : []),
          { label: 'Not delivered', value: f.failed, tone: f.failed ? 'danger' as const : undefined },
          { label: 'Not sent', value: f.skipped },
          ...(m.channel === 'sms' ? [{ label: 'SMS used', value: f.parts }] : []),
        ]} />
      )}
      <Card title="What it said">
        <p style={{ whiteSpace: 'pre-wrap', margin: 0 }}>{m.body}</p>
        {m.channel === 'sms' && <p className={ui.muted}>Delivery is asked of the provider for three days; "Sent" means the provider took it and has not said more yet.</p>}
      </Card>
      {m.status !== 'scheduled' && <Recipients m={m} />}
      <ReasonDialog open={cancelling} title="Cancel this message" what="Why is it cancelled?" submit="Cancel it" onClose={() => setCancelling(false)}
        onSubmit={async (reason) => { await post(`/api/messages/${id}/cancel`, { reason }); setTick((x) => x + 1) }} />
    </div>
  )
}

function Recipients({ m }: { m: MessageFull }) {
  const ui = useUi()
  const [status, setStatus] = useState('')
  const [q, setQ] = useState('')
  const [page, setPage] = useState(1)
  const [per, setPer] = useState(100)
  const params = new URLSearchParams({ ...(status ? { status } : {}), ...(q ? { q } : {}), page: String(page), per_page: String(per) })
  const { data, loading, error } = useLoad(() => get<{ rows: RecipientRow[]; total: number }>(`/api/messages/${m.id}/recipients?${params}`),
    [params.toString(), m.figures.sent, m.figures.delivered, m.figures.failed, m.figures.queued])
  const columns: Column<RecipientRow>[] = [
    { key: 'name', label: 'Name', render: (r) => (r.member_id ? <a href={`/app/members/${r.member_id}`} onClick={(e) => { e.preventDefault(); go(`/members/${r.member_id}`) }}>{r.name}</a> : r.name) },
    { key: 'to', label: m.channel === 'sms' ? 'Number' : 'E-mail', render: (r) => r.to ?? '' },
    { key: 'status', label: '', render: (r) => <Badge appearance="tint" color={STATUS[r.status][1]}>{STATUS[r.status][0]}</Badge> },
    { key: 'why', label: '', render: (r) => (r.skip_reason ? m.skip_labels[r.skip_reason] ?? r.skip_reason : r.error ?? '') },
  ]
  return (
    <Card title="Who it went to">
      <div className={ui.form}>
        <TabList selectedValue={status} onTabSelect={(_, d) => { setStatus(String(d.value)); setPage(1) }} size="small">
          <Tab value="">Everyone</Tab>
          {m.channel === 'sms' && <Tab value="delivered">Delivered</Tab>}
          <Tab value="sent">{m.channel === 'sms' ? 'Sent, not confirmed' : 'Sent'}</Tab>
          <Tab value="failed">Not delivered</Tab><Tab value="skipped">Not sent</Tab>
        </TabList>
        <ListBar q={q} onQ={(v) => { setQ(v); setPage(1) }} label="Find someone" name="recipients" total={data?.total ?? null} />
        <ErrorBar error={error} />
        <DataTable label="Who it went to" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={560} empty="Nobody here." />
        {data && data.total > 0 && <Pager page={page} per={per} total={data.total} options={[50, 100, 200]} onPage={setPage} onPer={(n) => { setPer(n); setPage(1) }} />}
      </div>
    </Card>
  )
}
