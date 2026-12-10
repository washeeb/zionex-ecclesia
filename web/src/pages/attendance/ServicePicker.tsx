import { Badge, Button, Checkbox, Field, Input, Select } from '@fluentui/react-components'
import { AddRegular, PlayRegular } from '@fluentui/react-icons'
import { Card } from '@washeeb/zionex-office-ui'
import { useCallback, useEffect, useState } from 'react'
import { get, post } from '../../api'
import { ErrorBar, FormDialog, Loading, useUi } from '../../components/ui'
import type { ServiceRow, Today } from '../../types'

const KEY = 'zoe-desk-service'

/** The service a desk is checking people into: kept for this browser tab, so a refresh stays on it. */
export function useDeskService(): [string | null, (id: string | null) => void] {
  const [id, setId] = useState<string | null>(() => sessionStorage.getItem(KEY))
  const set = useCallback((v: string | null) => { if (v) sessionStorage.setItem(KEY, v); else sessionStorage.removeItem(KEY); setId(v) }, [])
  return [id, set]
}

export const when = (s: { held_on: string; starts_at: string | null }) =>
  `${new Date(`${s.held_on}T00:00`).toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' })}${s.starts_at ? `, ${s.starts_at}` : ''}`

/** Choose today's service: one already open, today's regular service to start, or a one-off. */
export function ServicePicker({ onPick, children }: { onPick: (id: string) => void; children?: boolean }) {
  const ui = useUi()
  const [today, setToday] = useState<Today | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [oneOff, setOneOff] = useState(false)
  useEffect(() => { void get<Today>('/api/services/today').then(setToday).catch(setError) }, [])
  if (!today) return error ? <ErrorBar error={error} /> : <Loading />
  const open = today.open.filter((s) => !children || s.has_children)
  const toStart = today.to_start.filter((t) => !children || t.has_children)
  const start = async (body: object) => { setError(null); try { onPick((await post<{ id: string }>('/api/services', body)).id) } catch (e) { setError(e) } }

  return (
    <Card title="Which service?" actions={<Button icon={<AddRegular />} onClick={() => setOneOff(true)}>One-off service</Button>}>
      <ErrorBar error={error} />
      <div className={ui.form}>
        {open.map((s: ServiceRow) => (
          <div key={s.id} className={ui.row} style={{ justifyContent: 'space-between' }}>
            <div><strong>{s.name}</strong> <span className={ui.muted}>· {s.unit.name} · {when(s)} · {s.checked_in} checked in</span>{' '}
              {s.has_children && <Badge appearance="tint">Children's check-in</Badge>}</div>
            <Button appearance="primary" onClick={() => onPick(s.id)}>Open</Button>
          </div>
        ))}
        {toStart.map((t) => (
          <div key={t.id} className={ui.row} style={{ justifyContent: 'space-between' }}>
            <div><strong>{t.name}</strong> <span className={ui.muted}>· {t.unit.name} · today, {t.starts_at} · not started</span></div>
            <Button icon={<PlayRegular />} onClick={() => void start({ service_time_id: t.id })}>Start</Button>
          </div>
        ))}
        {open.length === 0 && toStart.length === 0 && (
          <p className={ui.muted}>No service today{children ? ' with children\'s check-in' : ''}. Start a one-off service, or add the regular service times
            under Service times & rooms.</p>
        )}
      </div>
      {oneOff && <OneOff assemblies={today.assemblies} children={!!children} onClose={() => setOneOff(false)} onStart={start} />}
    </Card>
  )
}

export function OneOff({ assemblies, children, onClose, onStart }: {
  assemblies: Today['assemblies']; children: boolean; onClose: () => void; onStart: (b: object) => Promise<void>
}) {
  const [v, setV] = useState({ unit_id: assemblies.length === 1 ? assemblies[0].id : '', name: '', starts_at: '', has_children: children })
  return (
    <FormDialog open title="Start a one-off service" submit="Start" onClose={onClose}
      onSubmit={() => onStart({ ...v, starts_at: v.starts_at || null })}>
      <Field label="Assembly" required>
        <Select value={v.unit_id} onChange={(_, x) => setV({ ...v, unit_id: x.value })}>
          <option value="">Choose…</option>
          {assemblies.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
        </Select>
      </Field>
      <Field label="Name" required hint="Crusade night, funeral service, thanksgiving…"><Input value={v.name} onChange={(_, x) => setV({ ...v, name: x.value })} /></Field>
      <Field label="Starts at"><Input type="time" value={v.starts_at} onChange={(_, x) => setV({ ...v, starts_at: x.value })} /></Field>
      <Checkbox label="Children's check-in for this service" checked={v.has_children} onChange={(_, x) => setV({ ...v, has_children: !!x.checked })} />
    </FormDialog>
  )
}
