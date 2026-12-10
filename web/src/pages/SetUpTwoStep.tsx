import { Button, Field, Input, Link, MessageBar, MessageBarBody, makeStyles, tokens } from '@fluentui/react-components'
import { startRegistration } from '@simplewebauthn/browser'
import { useState } from 'react'
import { get, post, put } from '../api'
import { ErrorBar } from '../components/ui'
import { useSession } from '../session'
import { AuthCard } from './SignIn'

const useStyles = makeStyles({
  qr: { width: '200px', height: '200px', alignSelf: 'center', backgroundColor: '#fff', padding: tokens.spacingHorizontalS, borderRadius: tokens.borderRadiusMedium },
  secret: { fontFamily: tokens.fontFamilyMonospace, wordBreak: 'break-all' },
  codes: { fontFamily: tokens.fontFamilyMonospace, display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(190px, 1fr))', gap: '4px 24px',
    margin: 0, paddingLeft: tokens.spacingHorizontalXL },
})

/** Add an authenticator app (scan, type a code, keep the recovery codes) or a passkey. Used at sign-in and under My account. */
export function TwoStepChoices({ onDone }: { onDone: () => void }) {
  const s = useStyles()
  const [app, setApp] = useState<{ secret: string; qr: string } | null>(null)
  const [code, setCode] = useState('')
  const [codes, setCodes] = useState<string[] | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [busy, setBusy] = useState(false)
  const run = async (fn: () => Promise<void>) => {
    setBusy(true)
    setError(null)
    try { await fn() } catch (e) { setError(e) } finally { setBusy(false) }
  }

  if (codes) {
    return (
      <>
        <MessageBar intent="success"><MessageBarBody>Your authenticator app is set up.</MessageBarBody></MessageBar>
        <p>Keep these recovery codes somewhere safe (printed, or in a password manager). Each works once if you lose your phone. They are shown only now.</p>
        <ol className={s.codes}>{codes.map((c) => <li key={c}>{c}</li>)}</ol>
        <Button appearance="primary" onClick={onDone}>I have kept them</Button>
      </>
    )
  }
  if (app) {
    return (
      <form onSubmit={(e) => { e.preventDefault(); void run(async () => setCodes((await post<{ recovery_codes: string[] }>('/auth/two-step/app/confirm', { code: code.trim() })).recovery_codes)) }}
        style={{ display: 'contents' }}>
        <p>Scan this with your authenticator app (Microsoft Authenticator, Google Authenticator or similar), then type the code it shows.</p>
        <img className={s.qr} src={app.qr} alt="QR code for the authenticator app" />
        <p>Cannot scan? Type this key into the app: <span className={s.secret}>{app.secret}</span></p>
        <ErrorBar error={error} />
        <Field label="Code from the app" required>
          <Input value={code} onChange={(_, d) => setCode(d.value)} inputMode="numeric" autoComplete="one-time-code" autoFocus />
        </Field>
        <Button type="submit" appearance="primary" disabled={busy || !code.trim()}>Confirm</Button>
        <Link onClick={() => setApp(null)}>Back</Link>
      </form>
    )
  }
  return (
    <>
      <ErrorBar error={error} />
      <Button appearance="primary" disabled={busy} onClick={() => void run(async () => setApp(await post('/auth/two-step/app/start')))}>
        Use an authenticator app
      </Button>
      <Button disabled={busy} onClick={() => void run(async () => {
        const options = await get<Record<string, unknown>>('/auth/passkeys/options')
        // eslint-disable-next-line @typescript-eslint/no-explicit-any
        const passkey = await startRegistration({ optionsJSON: options as any })
        await post('/auth/passkeys', { name: deviceName(), passkey: JSON.stringify(passkey) })
        onDone()
      })}>
        Use a passkey on this device (fingerprint, face or PIN)
      </Button>
    </>
  )
}

export function deviceName(): string {
  const ua = navigator.userAgent
  const os = /Android/.test(ua) ? 'Android' : /iPhone|iPad/.test(ua) ? 'iPhone or iPad' : /Mac/.test(ua) ? 'Mac' : /Windows/.test(ua) ? 'Windows' : 'This device'
  return `${os} (${new Date().toLocaleDateString()})`
}

/** Shown after sign-in to someone whose role needs a second step and who has none yet. */
export function SetUpTwoStep() {
  const { refresh } = useSession()
  return (
    <AuthCard>
      <p><strong>Set up a second step.</strong> Your role can see or change sensitive things, so signing in needs more than a password.</p>
      <TwoStepChoices onDone={() => void refresh()} />
      <Link onClick={() => void post('/auth/sign-out').then(refresh)}>Sign out</Link>
    </AuthCard>
  )
}

/** Shown to someone whose password was set for them. */
export function ChangePassword() {
  const { refresh } = useSession()
  const [current, setCurrent] = useState('')
  const [password, setPassword] = useState('')
  const [confirm, setConfirm] = useState('')
  const [error, setError] = useState<unknown>(null)
  const submit = async () => {
    setError(null)
    if (password !== confirm) return setError(new Error('The two new passwords are not the same.'))
    try {
      await put('/api/account/password', { current, password, password_confirmation: confirm })
      await refresh()
    } catch (e) { setError(e) }
  }
  return (
    <AuthCard>
      <p><strong>Choose your own password.</strong> The one you used was set for you. Use at least 12 characters, mixing letters with numbers or symbols.</p>
      <ErrorBar error={error} />
      <form onSubmit={(e) => { e.preventDefault(); void submit() }} style={{ display: 'contents' }}>
        <Field label="Password you were given" required><Input type="password" value={current} onChange={(_, d) => setCurrent(d.value)} autoComplete="current-password" /></Field>
        <Field label="New password" required><Input type="password" value={password} onChange={(_, d) => setPassword(d.value)} autoComplete="new-password" /></Field>
        <Field label="New password again" required><Input type="password" value={confirm} onChange={(_, d) => setConfirm(d.value)} autoComplete="new-password" /></Field>
        <Button type="submit" appearance="primary">Save and continue</Button>
      </form>
    </AuthCard>
  )
}
