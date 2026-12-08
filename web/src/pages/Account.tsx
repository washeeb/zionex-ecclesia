import { Button, Field, Input, Table, TableBody, TableCell, TableRow } from '@fluentui/react-components'
import { useCallback, useEffect, useState } from 'react'
import { del, get, post, put } from '../api'
import { ErrorBar, FormDialog, PageHeader, useUi } from '../components/ui'
import { useSession } from '../session'
import { TwoStepChoices } from './SetUpTwoStep'

type Passkey = { id: number; name: string; last_used_at: string | null; created_at: string }

export function Account() {
  const ui = useUi()
  const { me, refresh } = useSession()
  const [passkeys, setPasskeys] = useState<Passkey[]>([])
  const [error, setError] = useState<unknown>(null)
  const [pw, setPw] = useState({ current: '', password: '', password_confirmation: '' })
  const [pwDone, setPwDone] = useState(false)
  const [adding, setAdding] = useState(false)
  const [disabling, setDisabling] = useState(false)
  const [off, setOff] = useState({ password: '', code: '' })
  const load = useCallback(() => get<Passkey[]>('/auth/passkeys').then(setPasskeys).catch(setError), [])
  useEffect(() => { void load() }, [load])
  const hasApp = !!me?.two_step.includes('app')

  return (
    <div className={ui.page}>
      <PageHeader title="My account" intro={me ? `${me.name} · ${me.email}` : undefined} />
      <ErrorBar error={error} />
      <div className={ui.card}>
        <h2 style={{ marginTop: 0 }}>Password</h2>
        <form className={ui.form} onSubmit={(e) => { e.preventDefault(); setError(null); setPwDone(false)
          void put('/api/account/password', { ...pw, current: pw.current }).then(() => { setPw({ current: '', password: '', password_confirmation: '' }); setPwDone(true) }).catch(setError) }}>
          <Field label="Current password" required><Input type="password" value={pw.current} onChange={(_, d) => setPw({ ...pw, current: d.value })} autoComplete="current-password" /></Field>
          <Field label="New password" required hint="At least 12 characters, letters with numbers or symbols."><Input type="password" value={pw.password} onChange={(_, d) => setPw({ ...pw, password: d.value })} autoComplete="new-password" /></Field>
          <Field label="New password again" required><Input type="password" value={pw.password_confirmation} onChange={(_, d) => setPw({ ...pw, password_confirmation: d.value })} autoComplete="new-password" /></Field>
          <div className={ui.row}><Button type="submit" appearance="primary">Change my password</Button>{pwDone && <span>Changed.</span>}</div>
        </form>
      </div>
      <div className={ui.card}>
        <h2 style={{ marginTop: 0 }}>Second step</h2>
        <p>{hasApp ? 'Authenticator app: on.' : 'Authenticator app: off.'} {me?.two_step.includes('signin_code') && 'A code is also sent to you by message.'}</p>
        <div className={ui.row}>
          {!hasApp && <Button onClick={() => setAdding(true)}>Set up an authenticator app or a passkey</Button>}
          {hasApp && <Button onClick={() => setDisabling(true)}>Turn the authenticator app off</Button>}
        </div>
        <h3>Passkeys</h3>
        {passkeys.length === 0 ? <p className={ui.muted}>None yet. A passkey lets you sign in with this device's fingerprint, face or PIN.</p> : (
          <Table size="small"><TableBody>{passkeys.map((p) => (
            <TableRow key={p.id}>
              <TableCell>{p.name}</TableCell>
              <TableCell className={ui.muted}>{p.last_used_at ? `Last used ${new Date(p.last_used_at).toLocaleDateString()}` : 'Not used yet'}</TableCell>
              <TableCell><Button size="small" onClick={() => void del(`/auth/passkeys/${p.id}`).then(load).then(refresh).catch(setError)}>Remove</Button></TableCell>
            </TableRow>))}</TableBody></Table>
        )}
        {hasApp && <Button onClick={() => setAdding(true)}>Add a passkey</Button>}
      </div>
      {adding && (
        <FormDialog open title="Add a second step" submit="Close" onClose={() => { setAdding(false); void load(); void refresh() }} onSubmit={async () => undefined}>
          <TwoStepChoices onDone={() => { setAdding(false); void load(); void refresh() }} />
        </FormDialog>
      )}
      {disabling && (
        <FormDialog open title="Turn the authenticator app off" submit="Turn off" onClose={() => setDisabling(false)}
          onSubmit={async () => { await post('/auth/two-step/app/disable', off); setOff({ password: '', code: '' }); await refresh() }}>
          <Field label="Your password" required><Input type="password" value={off.password} onChange={(_, d) => setOff({ ...off, password: d.value })} /></Field>
          <Field label="Code from the app" required><Input value={off.code} onChange={(_, d) => setOff({ ...off, code: d.value })} inputMode="numeric" /></Field>
        </FormDialog>
      )}
    </div>
  )
}
