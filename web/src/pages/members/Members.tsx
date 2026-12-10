import { Badge, Button, Field, Input, Select } from '@fluentui/react-components'
import { PersonAddRegular, PersonStarRegular } from '@fluentui/react-icons'
import { DataTable, FilterPanel, Pager, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useEffect, useState } from 'react'
import { get } from '../../api'
import { ErrorBar, ListBar, Loading, PageHeader, useUi } from '../../components/ui'
import { clearQuery, go, useQuery } from '../../router'
import { useSession } from '../../session'
import type { MemberChoices, MemberRow } from '../../types'
import { AddMember } from './AddMember'

type Filters = { unit_id: string; stage_id: string; status: string; stage_key: string; followup: string; since: string }
const none: Filters = { unit_id: '', stage_id: '', status: 'active', stage_key: '', followup: '', since: '' }

/** Members and visitors: searched and paged on the server, filtered by place, stage and status. */
export function MembersPage() {
  const ui = useUi()
  const { can } = useSession()
  const query = useQuery()
  const [choices, setChoices] = useState<MemberChoices | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [q, setQ] = useState(query.get('q') ?? '')
  const [typed, setTyped] = useState(q)
  // The portal's links arrive with their filter (?stage_key=first_timer&followup=none, ?since=…).
  const [f, setF] = useState<Filters>({ ...none, stage_key: query.get('stage_key') ?? '', followup: query.get('followup') ?? '', since: query.get('since') ?? '' })
  const [draft, setDraft] = useState<Filters>(f)
  const [page, setPage] = useState(1)
  const [per, setPer] = useState(50)
  const [adding, setAdding] = useState<'member' | 'visitor' | null>(null)
  const manage = can('members.manage')

  useEffect(() => { void get<MemberChoices>('/api/members/choices').then(setChoices).catch(setError) }, [])
  useEffect(() => {
    const n = query.get('new')
    if ((n === 'member' || n === 'visitor') && manage) { setAdding(n); clearQuery() }
  }, [query, manage])
  // Searching waits for a pause in typing, so the server is not asked at every key.
  useEffect(() => { const t = setTimeout(() => { setQ(typed); setPage(1) }, 300); return () => clearTimeout(t) }, [typed])

  const params = new URLSearchParams(Object.entries({ ...f, q }).filter(([, v]) => v !== ''))
  const { data, loading, error: loadError } = useLoad(() => get<{ rows: MemberRow[]; total: number }>(`/api/members?${params}&page=${page}&per_page=${per}`),
    [params.toString(), page, per])
  if (!choices) return error ? <ErrorBar error={error} /> : <Loading />

  const count = Object.entries(f).filter(([k, v]) => v !== '' && !(k === 'status' && v === 'active')).length
  const columns: Column<MemberRow>[] = [
    { key: 'ref', label: 'No.', width: 90, render: (m) => m.reference },
    { key: 'name', label: 'Name', render: (m) => <><div><strong>{m.name}</strong></div>{m.phone && <div className={ui.muted}>{m.phone}</div>}</> },
    { key: 'unit', label: 'Assembly', render: (m) => m.unit.name },
    { key: 'stage', label: 'Stage', render: (m) => <Badge appearance="tint" color={m.stage.key === 'first_timer' ? 'warning' : 'brand'}>{m.stage.name}</Badge> },
    { key: 'household', label: 'Household', render: (m) => m.household?.name ?? '' },
    { key: 'status', label: 'Status', render: (m) => (m.status === 'active' ? '' : <Badge appearance="outline" color="danger">{choices.statuses[m.status]}</Badge>) },
  ]

  return (
    <div className={ui.page}>
      <PageHeader title="Members" intro="Members and visitors at the assemblies you look after. Records close, never vanish; a person's details are erased only at their request."
        actions={manage && (
          <div className={ui.row}>
            <Button icon={<PersonStarRegular />} onClick={() => setAdding('visitor')}>Add first-timer</Button>
            <Button appearance="primary" icon={<PersonAddRegular />} onClick={() => setAdding('member')}>Add member</Button>
          </div>
        )} />
      <ErrorBar error={loadError || error} />
      <ListBar q={typed} onQ={setTyped} label="by name, number or phone" exportList="members" exportQuery={params.toString()} name="members" total={data?.total ?? null}>
        <FilterPanel count={count} onOpen={() => setDraft(f)} onClear={() => { setF(none); setDraft(none); setPage(1) }} onApply={() => { setF(draft); setPage(1) }}>
          <Field label="Place">
            <Select value={draft.unit_id} onChange={(_, x) => setDraft({ ...draft, unit_id: x.value })}>
              <option value="">Everywhere I look after</option>
              {choices.places.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
              {choices.assemblies.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
            </Select>
          </Field>
          <Field label="Stage">
            <Select value={draft.stage_id || (draft.stage_key ? `key:${draft.stage_key}` : '')}
              onChange={(_, x) => setDraft({ ...draft, stage_id: x.value.startsWith('key:') ? '' : x.value, stage_key: '' })}>
              <option value="">Any stage</option>
              {draft.stage_key && <option value={`key:${draft.stage_key}`}>{choices.stages.find((s) => s.key === draft.stage_key)?.name}</option>}
              {choices.stages.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
            </Select>
          </Field>
          <Field label="Status">
            <Select value={draft.status} onChange={(_, x) => setDraft({ ...draft, status: x.value })}>
              <option value="all">Any status</option>
              {Object.entries(choices.statuses).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
            </Select>
          </Field>
          <Field label="Follow-up">
            <Select value={draft.followup} onChange={(_, x) => setDraft({ ...draft, followup: x.value })}>
              <option value="">Any</option>
              <option value="none">Never followed up</option>
            </Select>
          </Field>
          <Field label="First visit on or after"><Input type="date" value={draft.since} onChange={(_, x) => setDraft({ ...draft, since: x.value })} /></Field>
        </FilterPanel>
      </ListBar>
      <div className={ui.card}>
        <DataTable label="Members" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={720}
          empty={q || count ? 'Nobody matches the search or filters.' : 'No members yet.'} onOpen={(m) => go(`/members/${m.id}`)} />
        {data && data.total > 0 && <Pager page={page} per={per} total={data.total} options={[25, 50, 100, 200]} onPage={setPage} onPer={(n) => { setPer(n); setPage(1) }} />}
      </div>
      {adding && <AddMember kind={adding} choices={choices} onClose={() => setAdding(null)} />}
    </div>
  )
}
