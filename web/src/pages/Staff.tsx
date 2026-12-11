import {
  Badge, Button, Field, Input, Menu, MenuItem, MenuList, MenuPopover, MenuTrigger, Select, Table, TableBody, TableCell, TableHeader, TableHeaderCell,
  TableRow, Tag, TagGroup,
} from '@fluentui/react-components'
import { AddRegular, MoreHorizontalRegular } from '@fluentui/react-icons'
import { count } from '@washeeb/zionex-office-ui/words'
import { useCallback, useEffect, useState } from 'react'
import { del, get, post, put } from '../api'
import { ErrorBar, FormDialog, ListBar, Loading, PageHeader, ReasonDialog, matches, useUi } from '../components/ui'
import { clearQuery, useQuery } from '../router'
import { useSession } from '../session'
import type { Department, Group, RoleRow, StaffRow, Unit } from '../types'

type Choices = { roles: RoleRow[]; units: Unit[]; departments: Department[]; groups: Group[] }
type Where = { role: string; unit_id: string; department_id: string; group_id: string }

/** Choose a role and where it is held: a place, a department at a place, or a group (as the role asks). */
function RoleAndPlace({ c, value, onChange }: { c: Choices; value: Where; onChange: (w: Where) => void }) {
  const role = c.roles.find((r) => r.key === value.role)
  const places = c.units.filter((u) => u.is_active && u.can_view && (role?.rank ? u.level === 'head_office' : true))
  return (
    <>
      <Field label="Role" required>
        <Select value={value.role} onChange={(_, d) => onChange({ ...value, role: d.value })}>
          <option value="">Choose…</option>
          {c.roles.filter((r) => r.is_active).map((r) => <option key={r.key} value={r.key}>{r.name}{r.two_step_required ? ' (second step)' : ''}</option>)}
        </Select>
      </Field>
      {role?.scope === 'group' ? (
        <Field label="Group" required>
          <Select value={value.group_id} onChange={(_, d) => onChange({ ...value, group_id: d.value })}>
            <option value="">Choose…</option>
            {c.groups.filter((g) => g.is_active).map((g) => <option key={g.id} value={g.id}>{g.name} ({g.unit.name})</option>)}
          </Select>
        </Field>
      ) : (
        <>
          <Field label={role?.rank ? 'Held for the whole church, at' : 'Held at'} required>
            <Select value={value.unit_id} onChange={(_, d) => onChange({ ...value, unit_id: d.value })}>
              <option value="">Choose…</option>
              {places.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
            </Select>
          </Field>
          {role?.scope === 'department' && (
            <Field label="Department" required>
              <Select value={value.department_id} onChange={(_, d) => onChange({ ...value, department_id: d.value })}>
                <option value="">Choose…</option>
                {c.departments.filter((d) => d.is_active).map((d) => <option key={d.id} value={d.id}>{d.name}</option>)}
              </Select>
            </Field>
          )}
        </>
      )}
    </>
  )
}

const whereBody = (w: Where) => ({ role: w.role, unit_id: w.unit_id || null, department_id: w.department_id || null, group_id: w.group_id || null })
const empty: Where = { role: '', unit_id: '', department_id: '', group_id: '' }

export function StaffPage() {
  const ui = useUi()
  const { can, access } = useSession()
  const [staff, setStaff] = useState<StaffRow[] | null>(null)
  const [c, setC] = useState<Choices>({ roles: [], units: [], departments: [], groups: [] })
  const [error, setError] = useState<unknown>(null)
  const [dialog, setDialog] = useState<{ kind: 'add' | 'give' | 'password' | 'close' | 'reset'; who?: StaffRow } | null>(null)
  const [person, setPerson] = useState({ name: '', email: '', phone: '', password: '' })
  const [where, setWhere] = useState<Where>(empty)
  const manage = can('staff.manage')
  const query = useQuery()
  const [q, setQ] = useState(query.get('q') ?? '')
  // Create → Staff member opens the form here (?new=1); a search result opens the list on that person (?q=).
  useEffect(() => {
    if (query.get('new') && manage) { setPerson({ name: '', email: '', phone: '', password: '' }); setWhere(empty); setDialog({ kind: 'add' }); clearQuery() }
    if (query.get('q') !== null) setQ(query.get('q') ?? '')
  }, [query, manage])

  const load = useCallback(async () => {
    try {
      const [s, r, u] = await Promise.all([get<StaffRow[]>('/api/staff'), get<{ roles: RoleRow[] }>('/api/roles'), get<Unit[]>('/api/units')])
      setStaff(s)
      const [d, g] = await Promise.all([
        get<{ departments: Department[] }>('/api/departments').then((x) => x.departments).catch(() => []),
        get<Group[]>('/api/groups').catch(() => []),
      ])
      setC({ roles: r.roles, units: u, departments: d, groups: g })
    } catch (e) { setError(e) }
  }, [])
  useEffect(() => { void load() }, [load])
  if (!staff) return error ? <ErrorBar error={error} /> : <Loading />
  const act = (fn: () => Promise<unknown>) => { setError(null); void fn().then(load).catch(setError) }
  const who = dialog?.who
  const shown = staff.filter((p) => matches(q, p.name, p.email, p.phone, ...p.roles.map((r) => `${r.name} ${r.unit.name} ${r.department?.name ?? ''} ${r.group?.name ?? ''}`)))

  return (
    <div className={ui.page}>
      <PageHeader title="Staff" intro="People who sign in to the back office, and the roles they hold. Accounts close, never vanish, so the audit trail keeps their names."
        actions={manage && <Button appearance="primary" icon={<AddRegular />} onClick={() => { setPerson({ name: '', email: '', phone: '', password: '' }); setWhere(empty); setDialog({ kind: 'add' }) }}>Add staff</Button>} />
      <ErrorBar error={error} />
      <ListBar q={q} onQ={setQ} label="staff" exportList="staff" name="staff" total={staff.length} />
      <div className={ui.card}>
        <Table size="small" className={ui.wide}>
          <TableHeader><TableRow>
            <TableHeaderCell>Name</TableHeaderCell><TableHeaderCell>Roles</TableHeaderCell><TableHeaderCell>Sign-in</TableHeaderCell><TableHeaderCell />
          </TableRow></TableHeader>
          <TableBody>
            {shown.length === 0 && <TableRow><TableCell colSpan={4} className={ui.muted}>{q ? `Nobody matches "${q}".` : 'No staff yet.'}</TableCell></TableRow>}
            {shown.map((p) => (
              <TableRow key={p.id}>
                <TableCell>
                  <div><strong>{p.name}</strong> {p.is_support && <Badge appearance="tint" color="important">SyncLytics support</Badge>}
                    {!p.is_active && <Badge appearance="outline" color="danger">{p.is_support ? 'Switched off' : 'Closed'}</Badge>}</div>
                  <div className={ui.muted}>{p.email}{p.phone && ` · ${p.phone}`}</div>
                </TableCell>
                <TableCell>
                  <TagGroup aria-label={`Roles of ${p.name}`} onDismiss={(_, d) => act(() => del(`/api/role-assignments/${d.value}`))}>
                    {p.roles.map((r) => (
                      <Tag key={r.id} value={r.id} size="small" dismissible={manage && r.can_take_away && !p.is_me}
                        dismissIcon={{ 'aria-label': `Take away ${r.name}` }}>
                        {r.name}: {r.group?.name ?? (r.department ? `${r.department.name}, ${r.unit.name}` : r.unit.name)}
                      </Tag>
                    ))}
                  </TagGroup>
                </TableCell>
                <TableCell>
                  <div>{p.two_step.length || p.passkeys ? [...p.two_step.map((m) => (m === 'app' ? 'App' : 'Code by message')), p.passkeys ? count(p.passkeys, 'passkey') : ''].filter(Boolean).join(', ') : 'Password only'}</div>
                  <div className={ui.muted}>{p.last_signed_in_at ? `Last: ${new Date(p.last_signed_in_at).toLocaleString()}` : 'Never signed in'}</div>
                </TableCell>
                <TableCell>
                  {manage && !p.is_me && (
                    <Menu>
                      <MenuTrigger disableButtonEnhancement><Button appearance="subtle" icon={<MoreHorizontalRegular />} aria-label={`Actions for ${p.name}`} /></MenuTrigger>
                      <MenuPopover><MenuList>
                        {!p.is_support && p.is_active && <MenuItem onClick={() => { setWhere(empty); setDialog({ kind: 'give', who: p }) }}>Give a role</MenuItem>}
                        {!p.is_support && p.is_active && <MenuItem onClick={() => { setPerson({ ...person, password: '' }); setDialog({ kind: 'password', who: p }) }}>Set a temporary password</MenuItem>}
                        {!p.is_support && p.is_active && <MenuItem onClick={() => act(() => put(`/api/staff/${p.id}/sign-in-method`, { method: p.signin_method === 'code' ? 'password' : 'code' }))}>
                          {p.signin_method === 'code' ? 'Stop sending a code by message' : 'Send a code by message at sign-in'}</MenuItem>}
                        {!p.is_support && (p.two_step.length > 0 || p.passkeys > 0) && <MenuItem onClick={() => setDialog({ kind: 'reset', who: p })}>Clear the second step (lost phone)</MenuItem>}
                        {p.is_active && (!p.is_support || (access?.rank ?? 0) >= 80) && <MenuItem onClick={() => setDialog({ kind: 'close', who: p })}>{p.is_support ? 'Switch off' : 'Close the account'}</MenuItem>}
                        {!p.is_active && <MenuItem onClick={() => act(() => post(`/api/staff/${p.id}/reopen`))}>{p.is_support ? 'Switch on' : 'Reopen the account'}</MenuItem>}
                      </MenuList></MenuPopover>
                    </Menu>
                  )}
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </div>

      {dialog?.kind === 'add' && (
        <FormDialog open title="Add staff" submit="Add" onClose={() => setDialog(null)}
          onSubmit={async () => { await post('/api/staff', { ...person, phone: person.phone || null, ...whereBody(where) }); await load() }}>
          <Field label="Full name" required><Input value={person.name} onChange={(_, d) => setPerson({ ...person, name: d.value })} /></Field>
          <Field label="E-mail address" required><Input type="email" value={person.email} onChange={(_, d) => setPerson({ ...person, email: d.value })} /></Field>
          <Field label="Phone"><Input value={person.phone} onChange={(_, d) => setPerson({ ...person, phone: d.value })} /></Field>
          <Field label="Starting password" required hint="Give it to them privately. They choose their own at the first sign-in.">
            <Input type="password" value={person.password} onChange={(_, d) => setPerson({ ...person, password: d.value })} autoComplete="new-password" />
          </Field>
          <RoleAndPlace c={c} value={where} onChange={setWhere} />
        </FormDialog>
      )}
      {dialog?.kind === 'give' && who && (
        <FormDialog open title={`Give ${who.name} a role`} submit="Give" onClose={() => setDialog(null)}
          onSubmit={async () => { await post(`/api/staff/${who.id}/roles`, whereBody(where)); await load() }}>
          <RoleAndPlace c={c} value={where} onChange={setWhere} />
        </FormDialog>
      )}
      {dialog?.kind === 'password' && who && (
        <FormDialog open title={`New password for ${who.name}`} submit="Set it" onClose={() => setDialog(null)}
          onSubmit={async () => { await put(`/api/staff/${who.id}/password`, { password: person.password }); await load() }}>
          <p>Give it to them privately. They must choose their own when they next sign in.</p>
          <Field label="Temporary password" required><Input type="password" value={person.password} onChange={(_, d) => setPerson({ ...person, password: d.value })} autoComplete="new-password" /></Field>
        </FormDialog>
      )}
      {dialog?.kind === 'close' && who && (
        <ReasonDialog open title={who.is_support ? 'Switch off the support account' : `Close ${who.name}'s account`} submit={who.is_support ? 'Switch off' : 'Close it'}
          what={who.is_support ? 'SyncLytics support will not be able to sign in until you switch it on again.' : 'They will not be able to sign in. The account can be reopened.'}
          onClose={() => setDialog(null)} onSubmit={async (reason) => { await post(`/api/staff/${who.id}/close`, { reason }); await load() }} />
      )}
      {dialog?.kind === 'reset' && who && (
        <ReasonDialog open title={`Clear ${who.name}'s second step`} submit="Clear it" onClose={() => setDialog(null)}
          what="Their authenticator app, recovery codes and passkeys stop working. If their role needs a second step, they set up a new one at the next sign-in."
          onSubmit={async (reason) => { await post(`/api/staff/${who.id}/reset-two-step`, { reason }); await load() }} />
      )}
    </div>
  )
}
