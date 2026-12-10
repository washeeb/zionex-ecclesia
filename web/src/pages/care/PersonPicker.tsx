import { Button, Field, Input } from '@fluentui/react-components'
import { DismissRegular, SearchRegular } from '@fluentui/react-icons'
import { useEffect, useState } from 'react'
import { get } from '../../api'
import { useUi } from '../../components/ui'
import type { MemberRow } from '../../types'

export type Person = { member: { id: string; name: string } | null; name: string }

/**
 * Who it is about: a member found by name, number or phone (for those who may see members), or someone who is not on
 * the records, by name.
 */
export function PersonPicker({ value, onChange, search, label = 'Who is it for?' }: {
  value: Person; onChange: (p: Person) => void; search: boolean; label?: string
}) {
  const ui = useUi()
  const [q, setQ] = useState('')
  const [found, setFound] = useState<MemberRow[]>([])
  useEffect(() => {
    if (!search || q.trim().length < 2) { setFound([]); return }
    const t = setTimeout(() => {
      void get<{ rows: MemberRow[] }>(`/api/members?q=${encodeURIComponent(q.trim())}&per_page=6`).then((r) => setFound(r.rows)).catch(() => setFound([]))
    }, 250)
    return () => clearTimeout(t)
  }, [q, search])

  if (value.member) {
    return (
      <Field label={label}>
        <div className={ui.row}>
          <strong>{value.member.name}</strong>
          <Button size="small" appearance="subtle" icon={<DismissRegular />} aria-label="Choose someone else" onClick={() => onChange({ member: null, name: '' })} />
        </div>
      </Field>
    )
  }
  return (
    <>
      {search && (
        <Field label={label} hint="A member: their name, number or phone.">
          <Input contentBefore={<SearchRegular />} value={q} onChange={(_, d) => setQ(d.value)} placeholder="Find a member" />
        </Field>
      )}
      {found.length > 0 && (
        <div role="list" aria-label="Members found">
          {found.map((m) => (
            <div role="listitem" key={m.id} className={ui.row}>
              <Button size="small" onClick={() => { onChange({ member: { id: m.id, name: m.name }, name: '' }); setQ(''); setFound([]) }}>Choose</Button>
              <span>{m.name} <span className={ui.muted}>· {m.reference} · {m.unit.name}{m.phone ? ` · ${m.phone}` : ''}</span></span>
            </div>
          ))}
        </div>
      )}
      <Field label={search ? 'Or someone who is not on the records' : label}>
        <Input value={value.name} onChange={(_, d) => onChange({ member: null, name: d.value })} placeholder="Their name" />
      </Field>
    </>
  )
}
