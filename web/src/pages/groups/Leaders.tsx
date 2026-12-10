import { DataTable, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useState } from 'react'
import { get } from '../../api'
import { ErrorBar, ListBar, PageHeader, matches, useUi } from '../../components/ui'
import { go } from '../../router'
import type { LeaderRow } from '../../types'

/** Everyone leading a department or a group (leaders, assistants, secretaries), with how to reach them. */
export function LeadersPage() {
  const ui = useUi()
  const [q, setQ] = useState('')
  const { data, loading, error } = useLoad(() => get<LeaderRow[]>('/api/leaders'), [])
  const rows = (data ?? []).filter((l) => matches(q, l.name, l.unit, l.member.name, l.role))
  const columns: Column<LeaderRow>[] = [
    { key: 'of', label: 'Leads', render: (l) => (l.what === 'group'
      ? <a href={`/app/groups/${l.id}`} onClick={(e) => { e.preventDefault(); go(`/groups/${l.id}`) }}>{l.name}</a> : <strong>{l.name}</strong>) },
    { key: 'unit', label: 'Place', render: (l) => l.unit },
    { key: 'role', label: 'Role', render: (l) => l.role },
    { key: 'who', label: 'Leader', render: (l) => <a href={`/app/members/${l.member.id}`} onClick={(e) => { e.preventDefault(); go(`/members/${l.member.id}`) }}>{l.member.name}</a> },
    { key: 'phone', label: 'Phone', render: (l) => l.member.phone ?? '' },
    { key: 'email', label: 'E-mail', render: (l) => l.member.email ?? '' },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Leaders" intro="Who leads each department and group, from the people listed in them." />
      <ErrorBar error={error} />
      <ListBar q={q} onQ={setQ} label="Find a leader" name="leaders" total={rows.length} exportList="leaders" />
      <div className={ui.card}>
        <DataTable label="Leaders" columns={columns} rows={rows} loading={loading} minWidth={760}
          empty={q ? 'Nobody matches.' : 'No leaders listed yet. Give someone the leader role in a group or a department.'} />
      </div>
    </div>
  )
}
