import { Badge, Button, Checkbox, Field, Input, Select, Tab, TabList, Textarea } from '@fluentui/react-components'
import { AddRegular } from '@fluentui/react-icons'
import { DataTable, FilterPanel, Pager, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useEffect, useState } from 'react'
import { get, post } from '../../api'
import { ErrorBar, FormDialog, ListBar, PageHeader, useUi } from '../../components/ui'
import { clearQuery, go, useQuery } from '../../router'
import { useSession } from '../../session'
import type { CareOptions, CareRow, MemberFull } from '../../types'
import { PersonPicker, type Person } from './PersonPicker'

type Filters = { status: string; kind: string; urgent: string; unassigned: string; due: string }
const none: Filters = { status: '', kind: '', urgent: '', unassigned: '', due: '' }
export const day = (d: string) => new Date(`${d}T00:00:00`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' })

/** Care cases: those given to the person, and (for those who give them out) every case they may see. */
export function CarePage() {
  const ui = useUi()
  const { can } = useSession()
  const query = useQuery()
  const manage = can('care.manage')
  const [scope, setScope] = useState(query.get('scope') === 'all' && manage ? 'all' : 'mine')
  const [f, setF] = useState<Filters>({ ...none, due: query.get('due') ?? '', unassigned: query.get('unassigned') ?? '' })
  const [draft, setDraft] = useState<Filters>(f)
  const [page, setPage] = useState(1)
  const [per, setPer] = useState(50)
  const [raising, setRaising] = useState<{ member: { id: string; name: string } | null } | null>(null)
  const [options, setOptions] = useState<CareOptions | null>(null)
  useEffect(() => { void get<CareOptions>('/api/care-cases/options').then(setOptions).catch(() => setOptions(null)) }, [])
  useEffect(() => {
    if (!query.get('new')) return
    const id = query.get('member_id')
    if (id) void get<MemberFull>(`/api/members/${id}`).then((m) => setRaising({ member: { id: m.id, name: m.name } })).catch(() => setRaising({ member: null }))
    else setRaising({ member: null })
    clearQuery()
  }, [query])

  const params = new URLSearchParams({ scope, ...Object.fromEntries(Object.entries(f).filter(([, v]) => v !== '')) })
  const { data, loading, error } = useLoad(() => get<{ rows: CareRow[]; total: number }>(`/api/care-cases?${params}&page=${page}&per_page=${per}`),
    [params.toString(), page, per])
  const count = Object.values(f).filter((v) => v !== '').length
  const columns: Column<CareRow>[] = [
    { key: 'ref', label: 'Case', render: (c) => <>{c.reference}{c.urgent && <> <Badge appearance="filled" color="danger">Urgent</Badge></>}
      {c.confidential && <> <Badge appearance="tint" color="informative">Confidential</Badge></>}</> },
    { key: 'person', label: 'For', render: (c) => <strong>{c.person}</strong> },
    { key: 'kind', label: 'Need', render: (c) => c.kind_label },
    { key: 'unit', label: 'Assembly', render: (c) => c.unit },
    { key: 'carers', label: 'Carers', render: (c) => (c.carers.length ? c.carers.join(', ') : <Badge appearance="tint" color="warning">Nobody yet</Badge>) },
    { key: 'next', label: 'Next contact', render: (c) => (c.status === 'closed' ? 'Closed' : c.next_contact_on
      ? <span style={c.overdue ? { fontWeight: 600 } : undefined}>{day(c.next_contact_on)}{c.overdue ? ' (overdue)' : ''}</span> : '') },
  ]

  return (
    <div className={ui.page}>
      <PageHeader title="Care cases" intro="People the church is caring for: who cares for them, the visits and calls, and when the next contact is due. Only those who need to know see a case."
        actions={(options?.assemblies.length ?? 0) > 0 && <Button appearance="primary" icon={<AddRegular />} onClick={() => setRaising({ member: null })}>Raise a care case</Button>} />
      <ErrorBar error={error} />
      {manage && (
        <TabList selectedValue={scope} onTabSelect={(_, d) => { setScope(String(d.value)); setPage(1) }}>
          <Tab value="mine">Given to me</Tab>
          <Tab value="all">All I give out</Tab>
        </TabList>
      )}
      <ListBar name="care cases" total={data?.total ?? null}>
        <FilterPanel count={count} onOpen={() => setDraft(f)} onClear={() => { setF(none); setDraft(none); setPage(1) }} onApply={() => { setF(draft); setPage(1) }}>
          <Field label="Status">
            <Select value={draft.status} onChange={(_, x) => setDraft({ ...draft, status: x.value })}>
              <option value="">Open</option><option value="closed">Closed</option><option value="all">Open or closed</option>
            </Select>
          </Field>
          <Field label="Need">
            <Select value={draft.kind} onChange={(_, x) => setDraft({ ...draft, kind: x.value })}>
              <option value="">Any</option>
              {Object.entries(options?.kinds ?? {}).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
            </Select>
          </Field>
          <Checkbox label="Urgent only" checked={draft.urgent === '1'} onChange={(_, x) => setDraft({ ...draft, urgent: x.checked ? '1' : '' })} />
          <Checkbox label="Contact due (today or earlier)" checked={draft.due === '1'} onChange={(_, x) => setDraft({ ...draft, due: x.checked ? '1' : '' })} />
          {manage && <Checkbox label="Nobody caring for it yet" checked={draft.unassigned === '1'}
            onChange={(_, x) => setDraft({ ...draft, unassigned: x.checked ? '1' : '' })} />}
        </FilterPanel>
      </ListBar>
      <div className={ui.card}>
        <DataTable label="Care cases" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={760}
          empty={count ? 'No case matches the filters.' : scope === 'mine' ? 'No care cases are given to you.' : 'No open care cases.'}
          onOpen={(c) => go(`/care/${c.id}`)} />
        {data && data.total > 0 && <Pager page={page} per={per} total={data.total} options={[25, 50, 100, 200]} onPage={setPage} onPer={(n) => { setPer(n); setPage(1) }} />}
      </div>
      {raising && options && <RaiseCase options={options} member={raising.member} onClose={() => setRaising(null)} />}
    </div>
  )
}

function RaiseCase({ options, member, onClose }: { options: CareOptions; member: { id: string; name: string } | null; onClose: () => void }) {
  const ui = useUi()
  const { can } = useSession()
  const [unit, setUnit] = useState(options.assemblies[0]?.id ?? '')
  const [person, setPerson] = useState<Person>({ member, name: '' })
  const [v, setV] = useState({ kind: '', summary: '', phone: '', urgent: false, confidential: false, next: '' })
  const [carers, setCarers] = useState<string[]>([])
  const [staff, setStaff] = useState<{ id: string; name: string }[]>([])
  const manages = options.assemblies.find((a) => a.id === unit)?.manage ?? false
  useEffect(() => {
    setCarers([])
    if (manages && unit) void get<{ id: string; name: string }[]>(`/api/care-cases/carers?unit_id=${unit}`).then(setStaff).catch(() => setStaff([]))
    else setStaff([])
  }, [unit, manages])

  return (
    <FormDialog open title="Raise a care case" submit="Raise the case" onClose={onClose}
      onSubmit={async () => {
        const r = await post<{ id: string }>('/api/care-cases', { unit_id: unit, member_id: person.member?.id ?? null, person_name: person.member ? null : person.name,
          person_phone: person.member ? null : v.phone || null, kind: v.kind, summary: v.summary, urgent: v.urgent, confidential: v.confidential,
          carers, next_contact_on: v.next || null })
        go(`/care/${r.id}`)
      }}>
      <Field label="Assembly" required>
        <Select value={unit} onChange={(_, x) => setUnit(x.value)}>
          {options.assemblies.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
        </Select>
      </Field>
      <PersonPicker value={person} onChange={setPerson} search={can('members.view')} />
      {!person.member && person.name && <Field label="Their phone"><Input type="tel" value={v.phone} onChange={(_, x) => setV({ ...v, phone: x.value })} /></Field>}
      <Field label="What kind of care?" required>
        <Select value={v.kind} onChange={(_, x) => setV({ ...v, kind: x.value })}>
          <option value="">Choose…</option>
          {Object.entries(options.kinds).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
        </Select>
      </Field>
      <Field label="What is the need?" required hint="Only those who care for this case, and the pastors who give it out, will read this.">
        <Textarea value={v.summary} onChange={(_, x) => setV({ ...v, summary: x.value })} rows={4} />
      </Field>
      <Checkbox label="Urgent" checked={v.urgent} onChange={(_, x) => setV({ ...v, urgent: !!x.checked })} />
      <Checkbox label="Confidential: only its carers and you will see it" checked={v.confidential} onChange={(_, x) => setV({ ...v, confidential: !!x.checked })} />
      {manages ? (
        // A group of checkboxes, not a Field: a Field gives its one control an id, and every checkbox in it would share it.
        <div role="group" aria-label="Carers" className={ui.form} style={{ gap: 0 }}>
          <strong>Carers</strong>
          {staff.length === 0 && <span className={ui.muted}>Nobody with pastoral care at this assembly yet.</span>}
          {staff.map((s) => <Checkbox key={s.id} label={s.name} checked={carers.includes(s.id)}
            onChange={(_, x) => setCarers(x.checked ? [...carers, s.id] : carers.filter((c) => c !== s.id))} />)}
        </div>
      ) : <p className={ui.muted}>The pastors at the assembly will see the case and give it to a carer{v.confidential ? '; a confidential case stays yours' : ''}.</p>}
      <Field label="First contact by"><Input type="date" value={v.next} onChange={(_, x) => setV({ ...v, next: x.value })} /></Field>
    </FormDialog>
  )
}
