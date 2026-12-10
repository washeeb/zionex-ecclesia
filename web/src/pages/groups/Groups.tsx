import { Badge } from '@fluentui/react-components'
import { DataTable, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useState } from 'react'
import { get } from '../../api'
import { ErrorBar, ListBar, PageHeader, matches, useUi } from '../../components/ui'
import { go } from '../../router'
import type { GroupListRow } from '../../types'

/** The groups the person may open (cells, fellowships, choirs, teams), with how many are in each. */
export function GroupsPage() {
  const ui = useUi()
  const [q, setQ] = useState('')
  const { data, loading, error } = useLoad(() => get<GroupListRow[]>('/api/groups'), [])
  const rows = (data ?? []).filter((g) => g.can_open && g.is_active && matches(q, g.name, g.unit.name, g.department?.name))
  const columns: Column<GroupListRow>[] = [
    { key: 'name', label: 'Group', render: (g) => <strong>{g.name}</strong> },
    { key: 'kind', label: 'Kind', render: (g) => <Badge appearance="tint">{({ cell: 'Home cell', fellowship: 'Fellowship', choir: 'Choir', team: 'Team' } as Record<string, string>)[g.kind] ?? 'Group'}</Badge> },
    { key: 'unit', label: 'Meets at', render: (g) => g.unit.name },
    { key: 'dept', label: 'Department', render: (g) => g.department?.name ?? '—' },
    { key: 'members', label: 'People', end: true, render: (g) => g.members },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Groups" intro="Open a group to see who is in it, its leaders and its meetings, and to record who came. Groups are added under Departments & groups." />
      <ErrorBar error={error} />
      <ListBar q={q} onQ={setQ} label="Find a group" name="groups" total={rows.length} exportList="groups" />
      <div className={ui.card}>
        <DataTable label="Groups" columns={columns} rows={rows} loading={loading} minWidth={600}
          empty={q ? 'No group matches.' : 'No groups you may open yet.'} onOpen={(g) => go(`/groups/${g.id}`)} />
      </div>
    </div>
  )
}
