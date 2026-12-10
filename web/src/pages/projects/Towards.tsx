import { Field, Select } from '@fluentui/react-components'
import { useEffect, useState } from 'react'
import { get } from '../../api'

type Towards = { id: string; number: string; name: string }

/**
 * "Towards a project" on the gift and cash book forms (part 8b): open projects of the place the money is recorded at,
 * or of a place above it. Shows nothing when there are none, or when the licence does not have projects.
 */
export function TowardsProject({ unitId, value, onChange, label = 'Towards a project' }: { unitId: string; value: string; onChange: (id: string) => void; label?: string }) {
  const [list, setList] = useState<Towards[]>([])
  useEffect(() => {
    if (!unitId) { setList([]); return }
    let live = true
    void get<{ data: Towards[] }>(`/api/projects/towards?unit_id=${unitId}`).then((x) => { if (live) setList(x.data) }).catch(() => { if (live) setList([]) })
    return () => { live = false }
  }, [unitId])
  // A project of another place is not offered here; forget a choice the new place does not have.
  useEffect(() => { if (value && !list.some((p) => p.id === value)) onChange('') }, [list, value, onChange])
  if (list.length === 0) return null
  return (
    <Field label={label}>
      <Select value={value} onChange={(_, x) => onChange(x.value)}>
        <option value="">None</option>{list.map((p) => <option key={p.id} value={p.id}>{p.name} ({p.number})</option>)}
      </Select>
    </Field>
  )
}
