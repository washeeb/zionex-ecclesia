import { Button, Field, Input, Select } from '@fluentui/react-components'
import { AddRegular } from '@fluentui/react-icons'
import { DataTable, Pager, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useState } from 'react'
import { get, post } from '../../api'
import { ErrorBar, FormDialog, ListBar, PageHeader, ReasonDialog, useUi } from '../../components/ui'
import { go } from '../../router'
import { at } from './Messages'

type Stop = { id: string; channel: 'sms' | 'email'; address: string; member: string | null; member_id: string | null; how: 'by_hand' | 'link'; note: string | null; by: string | null; at: string | null }

/** Numbers and e-mail addresses that asked for no more messages: nothing is sent to them. */
export function StopsPage() {
  const ui = useUi()
  const [q, setQ] = useState('')
  const [page, setPage] = useState(1)
  const [per, setPer] = useState(50)
  const [tick, setTick] = useState(0)
  const [adding, setAdding] = useState(false)
  const [removing, setRemoving] = useState<Stop | null>(null)
  const params = new URLSearchParams({ ...(q ? { q } : {}), page: String(page), per_page: String(per) })
  const { data, loading, error } = useLoad(() => get<{ rows: Stop[]; total: number; can_remove: boolean }>(`/api/message-stops?${params}`), [params.toString(), tick])
  const columns: Column<Stop>[] = [
    { key: 'address', label: 'Number or e-mail', render: (s) => s.address },
    { key: 'member', label: 'Member', render: (s) => (s.member_id ? <a href={`/app/members/${s.member_id}`} onClick={(e) => { e.preventDefault(); go(`/members/${s.member_id}`) }}>{s.member}</a> : '') },
    { key: 'how', label: 'How', render: (s) => (s.how === 'link' ? 'Stop link in an e-mail' : `${s.by ?? 'By hand'}${s.note ? `: ${s.note}` : ''}`) },
    { key: 'at', label: 'Since', render: (s) => (s.at ? at(s.at) : '') },
    { key: 'act', label: '', render: (s) => (data?.can_remove ? <Button size="small" onClick={() => setRemoving(s)}>Take off</Button> : '') },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Stop list" intro="Numbers and e-mail addresses that asked for no more messages. Nothing is sent to them, whoever writes the message."
        actions={<Button appearance="primary" icon={<AddRegular />} onClick={() => setAdding(true)}>Add a number or e-mail</Button>} />
      <ErrorBar error={error} />
      <ListBar q={q} onQ={(v) => { setQ(v); setPage(1) }} label="Find a number, e-mail or name" name="stop list" total={data?.total ?? null} />
      <div className={ui.card}>
        <DataTable label="Stop list" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={640} empty={q ? 'Nothing matches.' : 'Nobody has asked to stop.'} />
        {data && data.total > 0 && <Pager page={page} per={per} total={data.total} options={[25, 50, 100]} onPage={setPage} onPer={(n) => { setPer(n); setPage(1) }} />}
      </div>
      {adding && <AddStop onClose={() => setAdding(false)} onSaved={() => setTick((x) => x + 1)} />}
      <ReasonDialog open={!!removing} title={`Take ${removing?.address ?? ''} off the stop list`} what="Why may they get messages again? (For example: asked in person.)"
        submit="Take off" onClose={() => setRemoving(null)}
        onSubmit={async (reason) => { await post(`/api/message-stops/${removing!.id}/remove`, { reason }); setTick((x) => x + 1) }} />
    </div>
  )
}

function AddStop({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const [d, setD] = useState({ channel: 'sms', address: '', note: '' })
  return (
    <FormDialog open title="Stop messages to" submit="Add to the stop list" onClose={onClose} onSubmit={async () => { await post('/api/message-stops', d); onSaved() }}>
      <Field label="Messages by">
        <Select value={d.channel} onChange={(_, x) => setD({ ...d, channel: x.value })}><option value="sms">SMS</option><option value="email">E-mail</option></Select>
      </Field>
      <Field label={d.channel === 'sms' ? 'Phone number' : 'E-mail address'} required>
        <Input value={d.address} onChange={(_, x) => setD({ ...d, address: x.value })} maxLength={150} type={d.channel === 'sms' ? 'tel' : 'email'} />
      </Field>
      <Field label="Note" hint="How they asked (by phone, in person…)."><Input value={d.note} onChange={(_, x) => setD({ ...d, note: x.value })} maxLength={255} /></Field>
    </FormDialog>
  )
}
