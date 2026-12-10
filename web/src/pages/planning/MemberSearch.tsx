import { Button, Field, Input } from '@fluentui/react-components'
import { DismissRegular, SearchRegular } from '@fluentui/react-icons'
import { useEffect, useState } from 'react'
import { get } from '../../api'
import { useUi } from '../../components/ui'
import type { PersonFound } from '../../types'

/** Find a member through a screen's own people list (`url` takes ?q=): the server says who may be chosen. */
export function MemberSearch({ url, label, hint, value, onChange }: {
  url: string; label: string; hint?: string; value: { id: string; name: string } | null; onChange: (p: { id: string; name: string } | null) => void
}) {
  const ui = useUi()
  const [q, setQ] = useState('')
  const [found, setFound] = useState<PersonFound[]>([])
  useEffect(() => {
    if (q.trim().length < 2) { setFound([]); return }
    const t = setTimeout(() => { void get<PersonFound[]>(`${url}?q=${encodeURIComponent(q.trim())}`).then(setFound).catch(() => setFound([])) }, 250)
    return () => clearTimeout(t)
  }, [q, url])
  if (value) {
    return (
      <Field label={label}>
        <div className={ui.row}>
          <strong>{value.name}</strong>
          <Button size="small" appearance="subtle" icon={<DismissRegular />} aria-label="Choose someone else" onClick={() => onChange(null)} />
        </div>
      </Field>
    )
  }
  return (
    <>
      <Field label={label} hint={hint}>
        <Input contentBefore={<SearchRegular />} value={q} onChange={(_, d) => setQ(d.value)} placeholder="Name, number or phone" />
      </Field>
      {found.map((m) => (
        <div key={m.id} className={ui.row}>
          <Button size="small" onClick={() => { onChange({ id: m.id, name: m.name }); setQ('') }}>Choose</Button>
          <span>{m.name} <span className={ui.muted}>· {m.reference} · {m.unit}</span></span>
        </div>
      ))}
    </>
  )
}
