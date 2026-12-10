import { Badge, Button, Checkbox, Field, Input, Select, Table, TableBody, TableCell, TableHeader, TableHeaderCell, TableRow } from '@fluentui/react-components'
import { AddRegular } from '@fluentui/react-icons'
import { useCallback, useEffect, useState } from 'react'
import { get, patch, post } from '../api'
import { ExportMenu } from '@washeeb/zionex-office-ui'
import { ErrorBar, FormDialog, Loading, PageHeader, useUi } from '../components/ui'
import { clearQuery, useQuery } from '../router'
import type { Permission, RoleRow } from '../types'

type Data = { roles: RoleRow[]; permissions: Permission[]; scopes: Record<string, string>; can_manage: boolean }

const AREA: Record<string, string> = { church: 'Church', structure: 'Structure', departments: 'Departments', groups: 'Groups', staff: 'Staff', roles: 'Roles',
  licence: 'Licence', audit: 'Audit trail' }

/** Rename the starting roles to the church's own titles. Used by the set-up wizard. */
export function RoleTitles() {
  const ui = useUi()
  const [roles, setRoles] = useState<RoleRow[] | null>(null)
  const [names, setNames] = useState<Record<string, string>>({})
  const [error, setError] = useState<unknown>(null)
  const [saved, setSaved] = useState<string | null>(null)
  useEffect(() => { void get<Data>('/api/roles').then((d) => { setRoles(d.roles.filter((r) => r.is_system)); setNames(Object.fromEntries(d.roles.map((r) => [r.id, r.name]))) }).catch(setError) }, [])
  if (!roles) return error ? <ErrorBar error={error} /> : <Loading />
  const save = async (r: RoleRow) => {
    setError(null)
    try { await patch(`/api/roles/${r.id}`, { name: names[r.id] }); setSaved(r.id) } catch (e) { setError(e) }
  }
  return (
    <div className={ui.form}>
      <p className={ui.muted}>Titles differ between churches (Presiding elder, Assembly leader, Shepherd…). Rename any starting role; what it may do stays the same.</p>
      <ErrorBar error={error} />
      {roles.map((r) => (
        <form key={r.id} className={ui.row} onSubmit={(e) => { e.preventDefault(); void save(r) }}>
          <Input value={names[r.id] ?? ''} onChange={(_, d) => setNames({ ...names, [r.id]: d.value })} aria-label={`Title for ${r.name}`} style={{ minWidth: 260 }} />
          <Button type="submit" size="small" disabled={names[r.id] === r.name}>Save</Button>
          {saved === r.id && <span className={ui.muted}>Saved</span>}
        </form>
      ))}
    </div>
  )
}

export function RolesPage() {
  const ui = useUi()
  const [data, setData] = useState<Data | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [editing, setEditing] = useState<RoleRow | 'new' | null>(null)
  const [form, setForm] = useState<{ name: string; scope: string; permissions: string[] }>({ name: '', scope: 'place', permissions: [] })
  const load = useCallback(() => get<Data>('/api/roles').then(setData).catch(setError), [])
  useEffect(() => { void load() }, [load])
  // Create → Church role opens the form (?new=1).
  const query = useQuery()
  const canManage = !!data?.can_manage
  useEffect(() => {
    if (query.get('new') && canManage) { setForm({ name: '', scope: 'place', permissions: [] }); setEditing('new'); clearQuery() }
  }, [query, canManage])
  if (!data) return error ? <ErrorBar error={error} /> : <Loading />
  const label = Object.fromEntries(data.permissions.map((p) => [p.key, p.label]))
  const areas = [...new Set(data.permissions.map((p) => p.area))]
  const open = (r: RoleRow | 'new') => {
    setForm(r === 'new' ? { name: '', scope: 'place', permissions: [] } : { name: r.name, scope: r.scope, permissions: r.permissions })
    setEditing(r)
  }

  return (
    <div className={ui.page}>
      <PageHeader title="Roles" intro="What each role may do. A role is held at a place, for one department there, or for one group. Roles that touch staff, money, care or the licence need a second step."
        actions={<>
          <ExportMenu url="/api/export/roles" name="roles" total={data.roles.length} formats={['xlsx', 'csv']} />
          {data.can_manage && <Button appearance="primary" icon={<AddRegular />} onClick={() => open('new')}>Make a role</Button>}
        </>} />
      <ErrorBar error={error} />
      <div className={ui.card}>
        <Table size="small" className={ui.wide}>
          <TableHeader><TableRow><TableHeaderCell style={{ width: 220 }}>Role</TableHeaderCell><TableHeaderCell style={{ width: 120 }}>Held for</TableHeaderCell><TableHeaderCell>May</TableHeaderCell><TableHeaderCell style={{ width: 150 }} /></TableRow></TableHeader>
          <TableBody>
            {data.roles.map((r) => (
              <TableRow key={r.id}>
                <TableCell>
                  <strong>{r.name}</strong> {r.two_step_required && <Badge appearance="tint" color="warning">Second step</Badge>}
                  {!r.is_system && <Badge appearance="tint">Church's own</Badge>} {!r.is_active && <Badge appearance="outline" color="danger">Closed</Badge>}
                </TableCell>
                <TableCell>{data.scopes[r.scope]}</TableCell>
                <TableCell>
                  {r.permissions.includes('*') ? 'Everything' : r.permissions.map((p) => label[p] ?? p).join('; ')}
                  {r.later_permissions > 0 && <span className={ui.muted}> (+{r.later_permissions} for later parts: members, care, events…)</span>}
                </TableCell>
                <TableCell>
                  {data.can_manage && r.is_active && (r.rank === 0) && (
                    <div className={ui.row}>
                      <Button size="small" onClick={() => open(r)}>{r.is_system ? 'Rename' : 'Change'}</Button>
                      {!r.is_system && <Button size="small" onClick={() => void post(`/api/roles/${r.id}/close`).then(load).catch(setError)}>Close</Button>}
                    </div>
                  )}
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </div>
      {editing && (
        <FormDialog open title={editing === 'new' ? 'Make a role' : `Change ${editing.name}`} submit="Save" onClose={() => setEditing(null)}
          onSubmit={async () => {
            if (editing === 'new') await post('/api/roles', form)
            else await patch(`/api/roles/${editing.id}`, editing.is_system ? { name: form.name } : { name: form.name, permissions: form.permissions })
            await load()
          }}>
          <Field label="Name" required><Input value={form.name} onChange={(_, d) => setForm({ ...form, name: d.value })} /></Field>
          {editing === 'new' && (
            <Field label="Held for"><Select value={form.scope} onChange={(_, d) => setForm({ ...form, scope: d.value })}>
              {Object.entries(data.scopes).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select></Field>
          )}
          {(editing === 'new' || !editing.is_system) && areas.map((a) => (
            <fieldset key={a} style={{ border: 'none', padding: 0, margin: 0 }}>
              <legend><strong>{AREA[a] ?? a}</strong></legend>
              {data.permissions.filter((p) => p.area === a).map((p) => (
                <Checkbox key={p.key} label={p.label + (p.sensitive ? ' (needs a second step)' : '')} checked={form.permissions.includes(p.key)}
                  onChange={(_, d) => setForm({ ...form, permissions: d.checked ? [...form.permissions, p.key] : form.permissions.filter((x) => x !== p.key) })} />
              ))}
            </fieldset>
          ))}
        </FormDialog>
      )}
    </div>
  )
}
