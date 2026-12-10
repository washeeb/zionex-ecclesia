import { Badge, Button, Select, Tab, TabList } from '@fluentui/react-components'
import { DataTable, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useState } from 'react'
import { get, post } from '../../api'
import { ErrorBar, ListBar, PageHeader, ReasonDialog, matches, useUi } from '../../components/ui'
import { go } from '../../router'
import { useSession } from '../../session'
import type { FollowUpRow } from '../../types'
import { OutcomeDialog } from './MemberDetail'

const KINDS: Record<string, string> = { call: 'Call', visit: 'Visit', message: 'Message' }
const day = (d: string) => new Date(d).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' })

/** Follow-ups: the person's own to-do, and everyone's at the assemblies they look after. */
export function FollowUpsPage() {
  const ui = useUi()
  const { can } = useSession()
  const [scope, setScope] = useState<'mine' | 'all'>('mine')
  const [status, setStatus] = useState('open')
  const [q, setQ] = useState('')
  const [dialog, setDialog] = useState<{ done?: FollowUpRow; cancel?: FollowUpRow } | null>(null)
  const query = `scope=${scope}&status=${status}`
  const { data, loading, error, reload } = useLoad(() => get<FollowUpRow[]>(`/api/follow-ups?${query}`), [query])
  const rows = (data ?? []).filter((f) => matches(q, f.member.name, f.member.reference, f.member.phone, f.member.unit, f.assignee?.name))
  const columns: Column<FollowUpRow>[] = [
    { key: 'due', label: 'Due', width: 110, render: (f) => <span style={f.overdue ? { fontWeight: 600 } : undefined}>{day(f.due_on)}{f.overdue && <> <Badge color="danger" size="small">late</Badge></>}</span> },
    { key: 'what', label: 'What', width: 90, render: (f) => KINDS[f.kind] ?? f.kind },
    { key: 'who', label: 'Who', render: (f) => <><div><strong>{f.member.name}</strong> <span className={ui.muted}>{f.member.reference}</span></div>
      <div className={ui.muted}>{[f.member.phone, f.member.unit].filter(Boolean).join(' · ')}</div></> },
    ...(scope === 'all' ? [{ key: 'to', label: 'Given to', render: (f: FollowUpRow) => f.assignee?.name ?? <span className={ui.muted}>Nobody yet</span> }] : []),
    { key: 'status', label: status === 'open' ? '' : 'Outcome', render: (f) => (f.status === 'open' ? (f.can_close && (
      <div className={ui.row} onClick={(e) => e.stopPropagation()}>
        <Button size="small" onClick={() => setDialog({ done: f })}>Done</Button>
        {f.can_manage && <Button size="small" appearance="subtle" onClick={() => setDialog({ cancel: f })}>Cancel</Button>}
      </div>)) : <span className={ui.muted}>{f.outcome ?? f.status}</span>) },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Follow-ups" intro="Calls, visits and messages to make, most often to first-timers. What was said stays with the follow-up, out of the audit trail." />
      <ErrorBar error={error} />
      <div className={ui.row} style={{ justifyContent: 'space-between' }}>
        <TabList selectedValue={scope} onTabSelect={(_, d) => setScope(d.value as 'mine' | 'all')}>
          <Tab value="mine">Mine</Tab>
          {can('members.view') && <Tab value="all">Everyone's</Tab>}
        </TabList>
        <Select value={status} onChange={(_, d) => setStatus(d.value)} aria-label="Which follow-ups">
          <option value="open">Still to do</option><option value="done">Done</option><option value="cancelled">Cancelled</option><option value="all">All</option>
        </Select>
      </div>
      <ListBar q={q} onQ={setQ} label="follow-ups" exportList="followups" exportQuery={query} name="follow-ups" total={rows.length} />
      <div className={ui.card}>
        <DataTable label="Follow-ups" columns={columns} rows={rows} loading={loading} minWidth={640} onOpen={(f) => go(`/members/${f.member.id}`)}
          empty={status === 'open' ? 'Nothing to follow up.' : 'None.'} />
      </div>
      {dialog?.done && <OutcomeDialog onClose={() => setDialog(null)} onSubmit={async (outcome) => { await post(`/api/follow-ups/${dialog.done!.id}/done`, { outcome }); reload() }} />}
      {dialog?.cancel && (
        <ReasonDialog open title="Cancel this follow-up" what="It leaves the to-do list of the person it was given to." submit="Cancel it" onClose={() => setDialog(null)}
          onSubmit={async (reason) => { await post(`/api/follow-ups/${dialog.cancel!.id}/cancel`, { reason }); reload() }} />
      )}
    </div>
  )
}
