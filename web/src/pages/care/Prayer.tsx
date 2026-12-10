import { Badge, Button, Checkbox, Field, Radio, RadioGroup, Select, Tab, TabList, Textarea } from '@fluentui/react-components'
import { AddRegular } from '@fluentui/react-icons'
import { Pager, useLoad } from '@washeeb/zionex-office-ui'
import { useEffect, useState } from 'react'
import { get, post } from '../../api'
import { ErrorBar, FormDialog, ListBar, PageHeader, ReasonDialog, useUi } from '../../components/ui'
import { clearQuery, go, useQuery } from '../../router'
import { useSession } from '../../session'
import type { CareOptions, MemberFull, PrayerOptions, PrayerRow } from '../../types'
import { day } from './Care'
import { PersonPicker, type Person } from './PersonPicker'

/**
 * Prayer requests the person may read: their chains', the church's, and (for those who take them down or give out
 * care) the pastors'. Each person says when they prayed; answered prayers keep their testimony.
 */
export function PrayerPage() {
  const ui = useUi()
  const query = useQuery()
  const [status, setStatus] = useState('open')
  const [page, setPage] = useState(1)
  const [per, setPer] = useState(25)
  const [options, setOptions] = useState<PrayerOptions | null>(null)
  const [adding, setAdding] = useState<{ member: { id: string; name: string } | null } | null>(null)
  const [dialog, setDialog] = useState<{ answer: PrayerRow } | { close: PrayerRow } | { care: PrayerRow } | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [tick, setTick] = useState(0)
  useEffect(() => { void get<PrayerOptions>('/api/prayer-requests/options').then(setOptions).catch(() => setOptions(null)) }, [])
  useEffect(() => {
    if (!query.get('new')) return
    const id = query.get('member_id')
    if (id) void get<MemberFull>(`/api/members/${id}`).then((m) => setAdding({ member: { id: m.id, name: m.name } })).catch(() => setAdding({ member: null }))
    else setAdding({ member: null })
    clearQuery()
  }, [query])
  const { data, loading, error: loadError } = useLoad(() => get<{ rows: PrayerRow[]; total: number }>(`/api/prayer-requests?status=${status}&page=${page}&per_page=${per}`),
    [status, page, per, tick])
  const reload = () => setTick((t) => t + 1)
  const act = async (fn: () => Promise<unknown>) => { setError(null); try { await fn(); reload() } catch (e) { setError(e) } }

  return (
    <div className={ui.page}>
      <PageHeader title="Prayer requests" intro="Each request is shared only as widely as the person asked: the pastors, a prayer chain, or the church. Reading this list is recorded."
        actions={(options?.places.length ?? 0) > 0 && <Button appearance="primary" icon={<AddRegular />} onClick={() => setAdding({ member: null })}>Take down a request</Button>} />
      <ErrorBar error={loadError || error} />
      <TabList selectedValue={status} onTabSelect={(_, d) => { setStatus(String(d.value)); setPage(1) }}>
        <Tab value="open">Open</Tab><Tab value="answered">Answered</Tab><Tab value="closed">Closed</Tab>
      </TabList>
      <ListBar name="prayer requests" total={data?.total ?? null} />
      {loading && !data && <p className={ui.muted}>Loading…</p>}
      {data && data.rows.length === 0 && <p className={ui.muted}>{status === 'open' ? 'No open prayer requests for you.' : 'None.'}</p>}
      {data?.rows.map((p) => (
        <div key={p.id} className={ui.card}>
          <div className={ui.row} style={{ justifyContent: 'space-between' }}>
            <span><strong>{p.person}</strong> <span className={ui.muted}>· {p.unit} · {day(p.on)}{p.received_by ? ` · taken down by ${p.received_by}` : ''}</span></span>
            <span className={ui.row}>
              <Badge appearance="tint" color={p.sharing === 'pastors' ? 'informative' : 'brand'}>{p.chain ? `${p.chain} chain` : p.sharing_label}</Badge>
              {p.prayed > 0 && <Badge appearance="outline">Prayed {p.prayed}×</Badge>}
            </span>
          </div>
          <p style={{ whiteSpace: 'pre-wrap' }}>{p.request}</p>
          {p.status === 'answered' && <p><strong>Answered {p.answered_on ? day(p.answered_on) : ''}.</strong>{p.testimony ? <> <span style={{ whiteSpace: 'pre-wrap' }}>{p.testimony}</span></> : ''}</p>}
          {p.status === 'open' && (
            <div className={ui.row}>
              <Button size="small" appearance={p.i_prayed ? 'secondary' : 'primary'} onClick={() => void act(() => post(`/api/prayer-requests/${p.id}/prayed`))}>
                {p.i_prayed ? 'I prayed again' : 'I prayed'}</Button>
              {p.can.look && <Button size="small" onClick={() => setDialog({ answer: p })}>Answered</Button>}
              {p.can.case && <Button size="small" onClick={() => setDialog({ care: p })}>Make a care case</Button>}
              {p.can.look && <Button size="small" appearance="subtle" onClick={() => setDialog({ close: p })}>Close</Button>}
            </div>
          )}
          {p.care_case_id && <Button size="small" appearance="transparent" onClick={() => go(`/care/${p.care_case_id}`)}>Open its care case</Button>}
        </div>
      ))}
      {data && data.total > 0 && <Pager page={page} per={per} total={data.total} options={[25, 50, 100]} onPage={setPage} onPer={(n) => { setPer(n); setPage(1) }} />}

      {adding && options && <AddRequest options={options} member={adding.member} onClose={() => setAdding(null)} onSaved={reload} />}
      {dialog && 'answer' in dialog && <AnswerDialog p={dialog.answer} onClose={() => setDialog(null)} onSaved={reload} />}
      {dialog && 'care' in dialog && <ToCaseDialog p={dialog.care} onClose={() => setDialog(null)} />}
      <ReasonDialog open={!!dialog && 'close' in dialog} title="Close the request" what="It stops showing as open for everyone who prays for it." submit="Close"
        onClose={() => setDialog(null)} onSubmit={async (reason) => { if (dialog && 'close' in dialog) { await post(`/api/prayer-requests/${dialog.close.id}/close`, { reason }); reload() } }} />
    </div>
  )
}

function AddRequest({ options, member, onClose, onSaved }: { options: PrayerOptions; member: { id: string; name: string } | null; onClose: () => void; onSaved: () => void }) {
  const { can } = useSession()
  const [unit, setUnit] = useState(options.places.find((p) => p.level === 'assembly')?.id ?? options.places[0]?.id ?? '')
  const [person, setPerson] = useState<Person>({ member, name: '' })
  const [v, setV] = useState({ request: '', sharing: 'pastors', chain: '', anonymous: false })
  const chains = options.places.find((p) => p.id === unit)?.chains ?? []
  return (
    <FormDialog open title="Take down a prayer request" submit="Save" onClose={onClose}
      onSubmit={async () => {
        await post('/api/prayer-requests', { unit_id: unit, member_id: person.member?.id ?? null, person_name: person.member ? null : person.name || null,
          anonymous: v.anonymous, request: v.request, sharing: v.sharing, chain_id: v.sharing === 'chain' ? v.chain : null })
        onSaved()
      }}>
      <Field label="Place" required>
        <Select value={unit} onChange={(_, x) => { setUnit(x.value); setV({ ...v, chain: '' }) }}>
          {options.places.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
        </Select>
      </Field>
      <PersonPicker value={person} onChange={setPerson} search={can('members.view')} label="Who is asking?" />
      <Field label="The request" required><Textarea value={v.request} rows={4} onChange={(_, x) => setV({ ...v, request: x.value })} /></Field>
      <Field label="Who may read it?" required hint="Ask the person; share it no wider than they want.">
        <RadioGroup value={v.sharing} onChange={(_, x) => setV({ ...v, sharing: x.value })}>
          {Object.entries(options.sharing).map(([k, l]) => <Radio key={k} value={k} label={l} disabled={k === 'chain' && chains.length === 0} />)}
        </RadioGroup>
      </Field>
      {v.sharing === 'chain' && (
        <Field label="Prayer chain" required>
          <Select value={v.chain} onChange={(_, x) => setV({ ...v, chain: x.value })}>
            <option value="">Choose…</option>
            {chains.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
          </Select>
        </Field>
      )}
      {v.sharing !== 'pastors' && <Checkbox label="Without their name (the pastors still see it)" checked={v.anonymous} onChange={(_, x) => setV({ ...v, anonymous: !!x.checked })} />}
    </FormDialog>
  )
}

function AnswerDialog({ p, onClose, onSaved }: { p: PrayerRow; onClose: () => void; onSaved: () => void }) {
  const [testimony, setTestimony] = useState('')
  return (
    <FormDialog open title="The prayer was answered" submit="Save" onClose={onClose}
      onSubmit={async () => { await post(`/api/prayer-requests/${p.id}/answered`, { testimony: testimony || null }); onSaved() }}>
      <Field label="Testimony" hint="What happened, if they want it shared with those who read the request.">
        <Textarea value={testimony} rows={4} onChange={(_, x) => setTestimony(x.value)} />
      </Field>
    </FormDialog>
  )
}

function ToCaseDialog({ p, onClose }: { p: PrayerRow; onClose: () => void }) {
  const [options, setOptions] = useState<CareOptions | null>(null)
  const [kind, setKind] = useState('')
  const [confidential, setConfidential] = useState(p.sharing === 'pastors')
  useEffect(() => { void get<CareOptions>('/api/care-cases/options').then(setOptions) }, [])
  return (
    <FormDialog open title="Make a care case" submit="Raise the case" onClose={onClose}
      onSubmit={async () => { const r = await post<{ id: string }>(`/api/prayer-requests/${p.id}/care-case`, { kind, confidential }); go(`/care/${r.id}`) }}>
      <p>The request becomes the case's need, at {p.unit}. Give it to carers on the case's page.</p>
      <Field label="What kind of care?" required>
        <Select value={kind} onChange={(_, x) => setKind(x.value)}>
          <option value="">Choose…</option>
          {Object.entries(options?.kinds ?? {}).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
        </Select>
      </Field>
      <Checkbox label="Confidential" checked={confidential} onChange={(_, x) => setConfidential(!!x.checked)} />
    </FormDialog>
  )
}
