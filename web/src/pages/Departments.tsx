import { Badge, Button, Checkbox, Field, Input, Select, Table, TableBody, TableCell, TableHeader, TableHeaderCell, TableRow } from '@fluentui/react-components'
import { AddRegular } from '@fluentui/react-icons'
import { useCallback, useEffect, useState } from 'react'
import { get, patch, post } from '../api'
import { ExportMenu } from '@washeeb/zionex-office-ui'
import { ErrorBar, FormDialog, Loading, PageHeader, ReasonDialog, useUi } from '../components/ui'
import { clearQuery, go, useQuery } from '../router'
import type { Department, Group, Unit } from '../types'

type DeptData = { departments: Department[]; suggested: string[]; can_manage: boolean }
const KINDS: Record<string, string> = { cell: 'Home cell', fellowship: 'Fellowship', choir: 'Choir', team: 'Team', group: 'Group' }

/** Departments, with the suggested list to tick (the set-up wizard uses this too). */
export function DepartmentsPanel() {
  const ui = useUi()
  const [data, setData] = useState<DeptData | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [name, setName] = useState('')
  const [renaming, setRenaming] = useState<Department | null>(null)
  const [closing, setClosing] = useState<Department | null>(null)
  const load = useCallback(() => get<DeptData>('/api/departments').then(setData).catch(setError), [])
  useEffect(() => { void load() }, [load])
  if (!data) return error ? <ErrorBar error={error} /> : <Loading />
  const have = new Set(data.departments.map((d) => d.name.toLowerCase()))
  const add = async (n: string) => {
    setError(null)
    try { await post('/api/departments', { name: n }); await load() } catch (e) { setError(e) }
  }

  return (
    <div className={ui.form}>
      <ErrorBar error={error} />
      {data.can_manage && (
        <>
          <div className={ui.row}>
            {data.suggested.map((s) => (
              <Checkbox key={s} label={s} checked={have.has(s.toLowerCase())} disabled={have.has(s.toLowerCase())} onChange={() => void add(s)} />
            ))}
          </div>
          <form className={ui.row} onSubmit={(e) => { e.preventDefault(); if (name.trim()) void add(name.trim()).then(() => setName('')) }}>
            <Input value={name} onChange={(_, d) => setName(d.value)} placeholder="Another department" aria-label="New department name" />
            <Button type="submit" icon={<AddRegular />}>Add</Button>
          </form>
        </>
      )}
      <Table size="small" className={ui.wide}>
        <TableHeader><TableRow><TableHeaderCell>Department</TableHeaderCell><TableHeaderCell>Code</TableHeaderCell><TableHeaderCell /></TableRow></TableHeader>
        <TableBody>
          {data.departments.map((d) => (
            <TableRow key={d.id}>
              <TableCell>{d.name} {!d.is_active && <Badge appearance="outline" color="danger">Closed</Badge>}</TableCell>
              <TableCell>{d.code}</TableCell>
              <TableCell>{data.can_manage && d.is_active && (
                <div className={ui.row}>
                  <Button size="small" onClick={() => { setName(d.name); setRenaming(d) }}>Rename</Button>
                  <Button size="small" onClick={() => setClosing(d)}>Close</Button>
                </div>
              )}</TableCell>
            </TableRow>
          ))}
        </TableBody>
      </Table>
      {renaming && (
        <FormDialog open title={`Rename ${renaming.name}`} submit="Rename" onClose={() => { setRenaming(null); setName('') }}
          onSubmit={async () => { await patch(`/api/departments/${renaming.id}`, { name }); await load() }}>
          <Field label="New name" required><Input value={name} onChange={(_, d) => setName(d.value)} /></Field>
        </FormDialog>
      )}
      {closing && (
        <ReasonDialog open title={`Close ${closing.name}`} submit="Close it" onClose={() => setClosing(null)}
          what="Close its groups first. Roles held for it stay on record but give nothing new."
          onSubmit={async (reason) => { await post(`/api/departments/${closing.id}/close`, { reason }); await load() }} />
      )}
    </div>
  )
}

function GroupsPanel() {
  const ui = useUi()
  const [groups, setGroups] = useState<Group[] | null>(null)
  const [units, setUnits] = useState<Unit[]>([])
  const [departments, setDepartments] = useState<Department[]>([])
  const [error, setError] = useState<unknown>(null)
  const [adding, setAdding] = useState(false)
  const [closing, setClosing] = useState<Group | null>(null)
  const [form, setForm] = useState({ unit_id: '', department_id: '', name: '', kind: 'cell' })
  const load = useCallback(() => Promise.all([get<Group[]>('/api/groups'), get<Unit[]>('/api/units'), get<DeptData>('/api/departments')])
    .then(([g, u, d]) => { setGroups(g); setUnits(u.filter((x) => x.level === 'assembly' && x.is_active)); setDepartments(d.departments.filter((x) => x.is_active)) })
    .catch(setError), [])
  useEffect(() => { void load() }, [load])
  // Create → Group opens the form (?new=group).
  const query = useQuery()
  useEffect(() => {
    if (query.get('new') === 'group' && units.length) { setForm({ unit_id: units[0].id, department_id: '', name: '', kind: 'cell' }); setAdding(true); clearQuery() }
  }, [query, units])
  if (!groups) return error ? <ErrorBar error={error} /> : <Loading />

  return (
    <div className={ui.form}>
      <ErrorBar error={error} />
      <div><Button icon={<AddRegular />} disabled={units.length === 0} onClick={() => { setForm({ unit_id: units[0]?.id ?? '', department_id: '', name: '', kind: 'cell' }); setAdding(true) }}>Add a group</Button></div>
      {groups.length === 0 ? <p className={ui.muted}>No groups yet.</p> : (
        <Table size="small" className={ui.wide}>
          <TableHeader><TableRow><TableHeaderCell>Group</TableHeaderCell><TableHeaderCell>Kind</TableHeaderCell><TableHeaderCell>Assembly</TableHeaderCell>
            <TableHeaderCell>Department</TableHeaderCell><TableHeaderCell /></TableRow></TableHeader>
          <TableBody>
            {groups.map((g) => (
              <TableRow key={g.id}>
                <TableCell>{g.can_open ? <a href={`/app/groups/${g.id}`} onClick={(e) => { e.preventDefault(); go(`/groups/${g.id}`) }}>{g.name}</a> : g.name} {!g.is_active && <Badge appearance="outline" color="danger">Closed</Badge>}</TableCell>
                <TableCell>{KINDS[g.kind] ?? g.kind}</TableCell>
                <TableCell>{g.unit.name}</TableCell>
                <TableCell>{g.department?.name ?? '—'}</TableCell>
                <TableCell>{g.can_manage && g.is_active && <Button size="small" onClick={() => setClosing(g)}>Close</Button>}</TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      )}
      {adding && (
        <FormDialog open title="Add a group" submit="Add" onClose={() => setAdding(false)}
          onSubmit={async () => { await post('/api/groups', { ...form, department_id: form.department_id || null }); await load() }}>
          <Field label="Name" required><Input value={form.name} onChange={(_, d) => setForm({ ...form, name: d.value })} /></Field>
          <Field label="Kind"><Select value={form.kind} onChange={(_, d) => setForm({ ...form, kind: d.value })}>
            {Object.entries(KINDS).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select></Field>
          <Field label="Meets at" required><Select value={form.unit_id} onChange={(_, d) => setForm({ ...form, unit_id: d.value })}>
            {units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}</Select></Field>
          <Field label="Department"><Select value={form.department_id} onChange={(_, d) => setForm({ ...form, department_id: d.value })}>
            <option value="">None (the assembly's own group)</option>
            {departments.map((d) => <option key={d.id} value={d.id}>{d.name}</option>)}</Select></Field>
        </FormDialog>
      )}
      {closing && (
        <ReasonDialog open title={`Close ${closing.name}`} submit="Close it" onClose={() => setClosing(null)} what="The group keeps its history."
          onSubmit={async (reason) => { await post(`/api/groups/${closing.id}/close`, { reason }); await load() }} />
      )}
    </div>
  )
}

export function DepartmentsPage() {
  const ui = useUi()
  return (
    <div className={ui.page}>
      <PageHeader title="Departments & groups" intro="Departments are set once for the whole church and run at every place. Groups meet at an assembly." />
      <div className={ui.card}>
        <div className={ui.header}><h2 style={{ margin: 0 }}>Departments</h2><ExportMenu url="/api/export/departments" name="departments" total={null} formats={['xlsx', 'csv']} /></div>
        <DepartmentsPanel />
      </div>
      <div className={ui.card}>
        <div className={ui.header}><h2 style={{ margin: 0 }}>Groups</h2><ExportMenu url="/api/export/groups" name="groups" total={null} formats={['xlsx', 'csv']} /></div>
        <GroupsPanel />
      </div>
    </div>
  )
}
