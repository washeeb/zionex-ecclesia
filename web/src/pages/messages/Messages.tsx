import { Badge, Button, Tab, TabList } from '@fluentui/react-components'
import { MailRegular, PhoneRegular } from '@fluentui/react-icons'
import { DataTable, Pager, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useState } from 'react'
import { get } from '../../api'
import { ErrorBar, ListBar, PageHeader, useUi } from '../../components/ui'
import { go } from '../../router'
import type { MessageRow, MessageStatus } from './types'

export const at = (iso: string) => new Date(iso).toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })

export function MessageStatusBadge({ status }: { status: MessageStatus }) {
  const map: Record<MessageStatus, [string, 'informative' | 'warning' | 'success' | 'danger' | 'subtle']> = {
    scheduled: ['Scheduled', 'informative'], sending: ['Sending', 'warning'], sent: ['Sent', 'success'], failed: ['Stopped', 'danger'], cancelled: ['Cancelled', 'subtle'],
  }
  const [label, color] = map[status]
  return <Badge appearance="tint" color={color}>{label}</Badge>
}

/** SMS and e-mails sent to members from the person's places, and those waiting to go. */
export function MessagesPage() {
  const ui = useUi()
  const [tab, setTab] = useState('sent')
  const [q, setQ] = useState('')
  const [page, setPage] = useState(1)
  const [per, setPer] = useState(50)
  const params = new URLSearchParams({ when: tab, ...(q ? { q } : {}) })
  const { data, loading, error } = useLoad(() => get<{ rows: MessageRow[]; total: number; can_send: boolean }>(`/api/messages?${params}&page=${page}&per_page=${per}`),
    [params.toString(), page, per])
  const columns: Column<MessageRow>[] = [
    { key: 'when', label: tab === 'sent' ? 'Sent' : 'Goes', render: (m) => at(m.send_at) },
    { key: 'what', label: 'Message', render: (m) => (
      <a href={`/app/messages/${m.id}`} onClick={(e) => { e.preventDefault(); go(`/messages/${m.id}`) }}>
        {m.channel === 'sms' ? 'SMS' : 'E-mail'}: {m.subject ?? m.preview}
      </a>) },
    { key: 'who', label: 'To', render: (m) => m.audience },
    { key: 'count', label: 'People', render: (m) => (m.status === 'scheduled' ? '' : `${m.to_send ?? 0}${m.channel === 'sms' && m.delivered ? ` · ${m.delivered} delivered` : ''}${m.failed ? ` · ${m.failed} not` : ''}`) },
    { key: 'status', label: '', render: (m) => <MessageStatusBadge status={m.status} /> },
    { key: 'by', label: 'By', render: (m) => m.by ?? '' },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Messages" intro="SMS and e-mails to members: to a place, groups, ministries or chosen people, now or at a set time."
        actions={data?.can_send && <div className={ui.row}>
          <Button appearance="primary" icon={<PhoneRegular />} onClick={() => go('/messages/new?channel=sms')}>New SMS</Button>
          <Button icon={<MailRegular />} onClick={() => go('/messages/new?channel=email')}>New e-mail</Button>
        </div>} />
      <ErrorBar error={error} />
      <TabList selectedValue={tab} onTabSelect={(_, d) => { setTab(String(d.value)); setPage(1) }}>
        <Tab value="sent">Sent</Tab><Tab value="scheduled">Scheduled</Tab>
      </TabList>
      <ListBar q={q} onQ={(v) => { setQ(v); setPage(1) }} label="Find a message" name="messages" total={data?.total ?? null} />
      <div className={ui.card}>
        <DataTable label="Messages" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={760}
          empty={q ? 'No message matches.' : tab === 'sent' ? 'No messages sent yet.' : 'Nothing waiting to go.'} />
        {data && data.total > 0 && <Pager page={page} per={per} total={data.total} options={[25, 50, 100]} onPage={setPage} onPer={(n) => { setPer(n); setPage(1) }} />}
      </div>
    </div>
  )
}
