import { Badge, Button, Field, Textarea } from '@fluentui/react-components'
import { useEffect, useState } from 'react'
import { get, post } from '../api'
import { ErrorBar, Loading, PageHeader, useUi } from '../components/ui'
import { useSession } from '../session'
import type { LicenceState } from '../types'

const STATE: Record<string, string> = { active: 'Active', warning: 'Ends soon', grace: 'In grace period', read_only: 'View only', unlicensed: 'Not activated' }

/** The licence: its state, limits and paid extras, the installation code, and where to enter a key. Also in the wizard. */
export function LicencePanel({ onActivated }: { onActivated?: () => void }) {
  const ui = useUi()
  const { refresh } = useSession()
  const [l, setL] = useState<LicenceState | null>(null)
  const [key, setKey] = useState('')
  const [error, setError] = useState<unknown>(null)
  useEffect(() => { void get<LicenceState>('/api/licence').then(setL).catch(setError) }, [])
  if (!l) return error ? <ErrorBar error={error} /> : <Loading />
  const activate = async () => {
    setError(null)
    try {
      setL(await post<LicenceState>('/api/licence', { key: key.trim() }))
      setKey('')
      await refresh()
      onActivated?.()
    } catch (e) { setError(e) }
  }
  const limit = (v: number | null | undefined) => (v == null ? 'no limit' : String(v))

  return (
    <div className={ui.form}>
      <div className={ui.row}>
        <Badge appearance="filled" color={l.read_only ? 'danger' : l.state === 'active' ? 'success' : 'warning'}>{STATE[l.state] ?? l.state}</Badge>
        {l.message && <span>{l.message}</span>}
      </div>
      {l.license_id && (
        <dl style={{ display: 'grid', gridTemplateColumns: 'max-content 1fr', gap: '4px 16px', margin: 0 }}>
          <dt>Licence</dt><dd style={{ margin: 0 }}>{l.license_id} for {l.customer}</dd>
          <dt>Until</dt><dd style={{ margin: 0 }}>{l.expires_at?.slice(0, 10)}{l.days_left != null && ` (${l.days_left} days)`}</dd>
          <dt>Assemblies</dt><dd style={{ margin: 0 }}>{limit(l.limits?.branches)}</dd>
          <dt>Staff accounts</dt><dd style={{ margin: 0 }}>{limit(l.limits?.users)}</dd>
          <dt>Paid extras</dt><dd style={{ margin: 0 }}>{l.extras?.map((x) => `${x.name}: ${x.on ? 'on' : 'off'}`).join(' · ')}</dd>
        </dl>
      )}
      <Field label="This installation's code" hint={`Send it to ${l.vendor_contact ?? l.vendor} to get or renew a licence key.`}>
        <Textarea readOnly value={l.installation_code ?? ''} resize="vertical" />
      </Field>
      <ErrorBar error={error} />
      <Field label="Licence key">
        <Textarea value={key} onChange={(_, d) => setKey(d.value)} placeholder="Paste the key you received" resize="vertical" />
      </Field>
      <div><Button appearance="primary" disabled={!key.trim()} onClick={() => void activate()}>Enter the key</Button></div>
    </div>
  )
}

export function LicencePage() {
  const ui = useUi()
  return (
    <div className={ui.page}>
      <PageHeader title="Licence" />
      <div className={ui.card}><LicencePanel /></div>
    </div>
  )
}
