import { Button, Field, Input, Select } from '@fluentui/react-components'
import { AddRegular, SearchRegular } from '@fluentui/react-icons'
import { DataTable, FilterPanel, Pager, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useEffect, useState } from 'react'
import { get, post, put } from '../../api'
import { ErrorBar, FormDialog, ListBar, PageHeader, useUi } from '../../components/ui'
import { go } from '../../router'
import type { Department, MemberRow, MinistryRow } from '../../types'

type Filters = { department_id: string; role: string }
const none: Filters = { department_id: '', role: '' }
const today = () => new Date().toLocaleDateString('en-CA')

/** Who serves in each department (ministry), at the places the person may see; the department's heads keep it. */
export function MinistriesPage() {
  const ui = useUi()
  const [q, setQ] = useState('')
  const [f, setF] = useState<Filters>(none)
  const [draft, setDraft] = useState<Filters>(none)
  const [page, setPage] = useState(1)
  const [per, setPer] = useState(50)
  const [tick, setTick] = useState(0)
  const [adding, setAdding] = useState(false)
  const [leaving, setLeaving] = useState<MinistryRow | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [departments, setDepartments] = useState<Department[]>([])
  useEffect(() => { void get<{ departments: Department[] }>('/api/departments').then((d) => setDepartments(d.departments.filter((x) => x.is_active))).catch(() => undefined) }, [])
  const params = new URLSearchParams(Object.entries({ ...f, q }).filter(([, v]) => v !== ''))
  const { data, loading, error: loadError } = useLoad(() => get<{ rows: MinistryRow[]; total: number; roles: Record<string, string>; can_add: boolean }>(
    `/api/ministries?${params}&page=${page}&per_page=${per}`), [params.toString(), page, per, tick])
  const roles = data?.roles ?? {}
  const act = async (fn: () => Promise<unknown>) => { setError(null); try { await fn(); setTick((t) => t + 1) } catch (e) { setError(e) } }
  const columns: Column<MinistryRow>[] = [
    { key: 'name', label: 'Name', render: (r) => <a href={`/app/members/${r.member.id}`} onClick={(e) => { e.preventDefault(); go(`/members/${r.member.id}`) }}>{r.member.name}</a> },
    { key: 'dept', label: 'Department', render: (r) => r.department.name },
    { key: 'unit', label: 'Place', render: (r) => r.unit },
    { key: 'role', label: 'Role', render: (r) => (r.can_manage ? (
      <Select size="small" aria-label={`Role of ${r.member.name}`} value={r.role} onChange={(_, x) => void act(() => put(`/api/ministries/${r.id}/role`, { role: x.value }))}>
        {Object.entries(roles).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
      </Select>) : r.role_label) },
    { key: 'phone', label: 'Phone', render: (r) => r.member.phone ?? '' },
    { key: 'act', label: '', render: (r) => r.can_manage && <Button size="small" appearance="subtle" onClick={() => setLeaving(r)}>Left</Button> },
  ]
  const count = Object.values(f).filter((v) => v !== '').length

  return (
    <div className={ui.page}>
      <PageHeader title="Ministries" intro="Who serves in each department, and their role there."
        actions={data?.can_add && <Button appearance="primary" icon={<AddRegular />} onClick={() => setAdding(true)}>Add someone</Button>} />
      <ErrorBar error={loadError || error} />
      <ListBar q={q} onQ={(v) => { setQ(v); setPage(1) }} label="Find a person" name="ministries" total={data?.total ?? null} exportList="ministries" exportQuery={params.toString()}>
        <FilterPanel count={count} onOpen={() => setDraft(f)} onClear={() => { setF(none); setDraft(none); setPage(1) }} onApply={() => { setF(draft); setPage(1) }}>
          <Field label="Department">
            <Select value={draft.department_id} onChange={(_, x) => setDraft({ ...draft, department_id: x.value })}>
              <option value="">Any</option>{departments.map((d) => <option key={d.id} value={d.id}>{d.name}</option>)}
            </Select>
          </Field>
          <Field label="Role">
            <Select value={draft.role} onChange={(_, x) => setDraft({ ...draft, role: x.value })}>
              <option value="">Any</option>{Object.entries(roles).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
            </Select>
          </Field>
        </FilterPanel>
      </ListBar>
      <div className={ui.card}>
        <DataTable label="Ministries" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={720}
          empty={q || count ? 'Nobody matches.' : 'Nobody is listed in a department yet.'} />
        {data && data.total > 0 && <Pager page={page} per={per} total={data.total} options={[25, 50, 100, 200]} onPage={setPage} onPer={(n) => { setPer(n); setPage(1) }} />}
      </div>
      {adding && <AddServing departments={departments} roles={roles} onClose={() => setAdding(false)} onSaved={() => setTick((t) => t + 1)} />}
      {leaving && (
        <FormDialog open title={`${leaving.member.name} left ${leaving.department.name}`} submit="Save" onClose={() => setLeaving(null)}
          onSubmit={async () => { await post(`/api/ministries/${leaving.id}/leave`, { left_on: today() }); setTick((t) => t + 1) }}>
          <p>They leave from today and stay in the department's history.</p>
        </FormDialog>
      )}
    </div>
  )
}

function AddServing({ departments, roles, onClose, onSaved }: { departments: Department[]; roles: Record<string, string>; onClose: () => void; onSaved: () => void }) {
  const ui = useUi()
  const [dept, setDept] = useState(departments[0]?.id ?? '')
  const [q, setQ] = useState('')
  const [found, setFound] = useState<MemberRow[]>([])
  const [chosen, setChosen] = useState<MemberRow | null>(null)
  const [role, setRole] = useState('member')
  useEffect(() => {
    if (q.trim().length < 2) { setFound([]); return }
    const t = setTimeout(() => { void get<{ rows: MemberRow[] }>(`/api/members?q=${encodeURIComponent(q.trim())}&per_page=6`).then((r) => setFound(r.rows)).catch(() => setFound([])) }, 250)
    return () => clearTimeout(t)
  }, [q])
  return (
    <FormDialog open title="Add someone to a department" submit="Add" onClose={onClose}
      onSubmit={async () => { if (!chosen) throw new Error('Choose the member first.'); await post('/api/ministries', { department_id: dept, member_id: chosen.id, role }); onSaved() }}>
      <Field label="Department" required><Select value={dept} onChange={(_, x) => setDept(x.value)}>{departments.map((d) => <option key={d.id} value={d.id}>{d.name}</option>)}</Select></Field>
      {chosen ? <p>Adding <strong>{chosen.name}</strong> ({chosen.unit.name}) <Button size="small" appearance="subtle" onClick={() => setChosen(null)}>Someone else</Button></p> : (
        <>
          <Field label="Member" hint="They serve at their own assembly.">
            <Input contentBefore={<SearchRegular />} value={q} onChange={(_, d) => setQ(d.value)} placeholder="Name, number or phone" />
          </Field>
          {found.map((m) => (
            <div key={m.id} className={ui.row}>
              <Button size="small" onClick={() => setChosen(m)}>Choose</Button>
              <span>{m.name} <span className={ui.muted}>· {m.reference} · {m.unit.name}</span></span>
            </div>
          ))}
        </>
      )}
      <Field label="Role"><Select value={role} onChange={(_, x) => setRole(x.value)}>{Object.entries(roles).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select></Field>
    </FormDialog>
  )
}
