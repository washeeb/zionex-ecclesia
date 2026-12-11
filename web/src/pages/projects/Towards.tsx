import { Field, Select } from '@fluentui/react-components'
import { useEffect, useState } from 'react'
import { get } from '../../api'

type Towards = { id: string; number: string; name: string }

/**
 * "Towards a project" on the gift and cash book forms (part 8b): open projects of the place the money is recorded at,
 * or of a place above it. Shows nothing when there are none, or when the licence does not have projects.
 */
export function TowardsProject({ unitId, value, onChange, label = 'Towards a project' }: { unitId: string; value: string; onChange: (id: string) => void; label?: string }) {
  // The list, with the place it was loaded for: until the current place's list has come, nothing is shown or forgotten.
  const [loaded, setLoaded] = useState<{ unitId: string; list: Towards[] }>({ unitId: '', list: [] })
  useEffect(() => {
    if (!unitId) return
    let live = true
    void get<{ data: Towards[] }>(`/api/projects/towards?unit_id=${unitId}`).then((x) => { if (live) setLoaded({ unitId, list: x.data }) })
      .catch(() => { if (live) setLoaded({ unitId, list: [] }) })
    return () => { live = false }
  }, [unitId])
  const ready = !unitId || loaded.unitId === unitId
  const list = unitId && ready ? loaded.list : []
  // A project of another place is not offered here; forget a choice the new place does not have.
  useEffect(() => { if (ready && value && !list.some((p) => p.id === value)) onChange('') }, [ready, list, value, onChange])
  if (list.length === 0) return null
  return (
    <Field label={label}>
      <Select value={value} onChange={(_, x) => onChange(x.value)}>
        <option value="">None</option>{list.map((p) => <option key={p.id} value={p.id}>{p.name} ({p.number})</option>)}
      </Select>
    </Field>
  )
}
