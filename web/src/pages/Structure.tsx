import { Badge, Button, Field, Input, Menu, MenuItem, MenuList, MenuPopover, MenuTrigger, Select, makeStyles, tokens } from '@fluentui/react-components'
import { MoreHorizontalRegular } from '@fluentui/react-icons'
import { useCallback, useEffect, useState } from 'react'
import { get, patch, post } from '../api'
import { ExportMenu } from '@washeeb/zionex-office-ui'
import { ErrorBar, FormDialog, Loading, PageHeader, ReasonDialog, useUi } from '../components/ui'
import { clearQuery, useQuery } from '../router'
import type { Church, Unit } from '../types'

const RANK = { head_office: 0, area: 1, district: 2, assembly: 3 } as const

const useStyles = makeStyles({
  row: { display: 'flex', alignItems: 'center', gap: tokens.spacingHorizontalS, padding: `${tokens.spacingVerticalXS} 0`,
    borderBottom: `1px solid ${tokens.colorNeutralStroke3}` },
  name: { flexGrow: 1, minWidth: 0 },
  code: { color: tokens.colorNeutralForeground3, fontFamily: tokens.fontFamilyMonospace, fontSize: tokens.fontSizeBase200 },
  closed: { opacity: 0.6 },
})

/** The church's places as a tree. Used on its own page and inside the set-up wizard. */
export function StructureTree() {
  const s = useStyles()
  const [units, setUnits] = useState<Unit[] | null>(null)
  const [church, setChurch] = useState<Church | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [adding, setAdding] = useState<Unit | null>(null)
  const [renaming, setRenaming] = useState<Unit | null>(null)
  const [closing, setClosing] = useState<Unit | null>(null)
  const [form, setForm] = useState({ level: 'assembly', name: '', code: '' })
  const load = useCallback(() => Promise.all([get<Unit[]>('/api/units'), get<Church>('/api/church')]).then(([u, c]) => { setUnits(u); setChurch(c) }).catch(setError), [])
  useEffect(() => { void load() }, [load])
  // Create → Place opens the form under the highest place this person may add under (?new=1).
  const query = useQuery()
  useEffect(() => {
    const top = query.get('new') ? units?.find((u) => u.can_add_under && u.is_active && childLevels(u).length > 0) : undefined
    if (top) { setForm({ level: childLevels(top).at(-1)!, name: '', code: '' }); setAdding(top); clearQuery() }
  }, [query, units]) // eslint-disable-line react-hooks/exhaustive-deps
  if (!units || !church) return error ? <ErrorBar error={error} /> : <Loading />

  const levelName = (l: string) => church.levels[l] ?? l
  const childLevels = (u: Unit) => (['area', 'district', 'assembly'] as const).filter((l) => RANK[l] > RANK[u.level]
    && (l !== 'area' || church.uses_areas) && (l !== 'district' || church.uses_districts))
  const children = (id: string | null) => units.filter((u) => u.parent_id === id)
  const render = (u: Unit, depth: number): React.ReactNode => (
    <div key={u.id}>
      <div className={`${s.row} ${u.is_active ? '' : s.closed}`} style={{ paddingLeft: depth * 24 }}>
        <div className={s.name}>
          <strong>{u.name}</strong> <span className={s.code}>{u.code}</span>
        </div>
        <Badge appearance="tint">{levelName(u.level)}</Badge>
        {!u.is_active && <Badge appearance="outline" color="danger">Closed</Badge>}
        {(u.can_add_under || u.can_change) && (
          <Menu>
            <MenuTrigger disableButtonEnhancement><Button appearance="subtle" icon={<MoreHorizontalRegular />} aria-label={`Actions for ${u.name}`} /></MenuTrigger>
            <MenuPopover><MenuList>
              {u.can_add_under && childLevels(u).length > 0 && <MenuItem onClick={() => { setForm({ level: childLevels(u).at(-1)!, name: '', code: '' }); setAdding(u) }}>Add a place under it</MenuItem>}
              {u.can_change && <MenuItem onClick={() => { setForm({ ...form, name: u.name }); setRenaming(u) }}>Rename</MenuItem>}
              {u.can_change && u.is_active && <MenuItem onClick={() => setClosing(u)}>Close</MenuItem>}
              {u.can_change && !u.is_active && <MenuItem onClick={() => void post(`/api/units/${u.id}/reopen`).then(load).catch(setError)}>Reopen</MenuItem>}
            </MenuList></MenuPopover>
          </Menu>
        )}
      </div>
      {children(u.id).map((c) => render(c, depth + 1))}
    </div>
  )

  return (
    <>
      <ErrorBar error={error} />
      {children(null).map((u) => render(u, 0))}
      {adding && (
        <FormDialog open title={`Add a place under ${adding.name}`} submit="Add" onClose={() => setAdding(null)}
          onSubmit={async () => { await post('/api/units', { parent_id: adding.id, level: form.level, name: form.name, code: form.code || null }); await load() }}>
          <Field label="Kind of place">
            <Select value={form.level} onChange={(_, d) => setForm({ ...form, level: d.value })}>
              {childLevels(adding).map((l) => <option key={l} value={l}>{levelName(l)}</option>)}
            </Select>
          </Field>
          <Field label="Name" required><Input value={form.name} onChange={(_, d) => setForm({ ...form, name: d.value })} /></Field>
          <Field label="Short code" hint="Made from the name if left empty."><Input value={form.code} onChange={(_, d) => setForm({ ...form, code: d.value.toUpperCase() })} /></Field>
        </FormDialog>
      )}
      {renaming && (
        <FormDialog open title={`Rename ${renaming.name}`} submit="Rename" onClose={() => setRenaming(null)}
          onSubmit={async () => { await patch(`/api/units/${renaming.id}`, { name: form.name }); await load() }}>
          <Field label="New name" required><Input value={form.name} onChange={(_, d) => setForm({ ...form, name: d.value })} /></Field>
        </FormDialog>
      )}
      {closing && (
        <ReasonDialog open title={`Close ${closing.name}`} submit="Close it" onClose={() => setClosing(null)}
          what="Closed places keep their history (attendance, giving) and can be reopened. Close the places under it first."
          onSubmit={async (reason) => { await post(`/api/units/${closing.id}/close`, { reason }); await load() }} />
      )}
    </>
  )
}

export function StructurePage() {
  const ui = useUi()
  return (
    <div className={ui.page}>
      <PageHeader title="Structure" intro="Head office and the areas, districts and assemblies under it. Places close, never vanish, so history keeps its place."
        actions={<ExportMenu url="/api/export/places" name="places" total={null} formats={['xlsx', 'csv']} />} />
      <div className={ui.card}><StructureTree /></div>
    </div>
  )
}
