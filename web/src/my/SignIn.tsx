import { Button, Checkbox, Field, Input, Link, MessageBar, MessageBarBody, makeStyles, tokens } from '@fluentui/react-components'
import { KeyMultipleRegular } from '@fluentui/react-icons'
import { startAuthentication } from '@simplewebauthn/browser'
import { AuthFrame } from '@washeeb/zionex-office-ui'
import { useEffect, useState, type ReactNode } from 'react'
import { get, post } from '../api'
import { ZOE } from '../brand'
import { ErrorBar } from '../components/ui'
import { go, useQuery } from './nav'
import type { Info, SignInStep } from './types'

const useStyles = makeStyles({
  or: { textAlign: 'center', color: tokens.colorNeutralForeground3 },
  muted: { margin: 0, color: tokens.colorNeutralForeground3 },
  people: { display: 'flex', flexDirection: 'column', gap: tokens.spacingVerticalS },
})

export function MemberFrame({ info, dark, children }: { info: Info | null; dark: boolean; children: ReactNode }) {
  return (
    <AuthFrame variation={ZOE} dark={dark} tagline="Member app"
      org={{ name: info?.name ?? 'Member app', logo: info?.has_logo ? '/api/church/logo' : null }}>
      {children}
    </AuthFrame>
  )
}

const passkeysWork = () => typeof window !== 'undefined' && 'PublicKeyCredential' in window

function useRun() {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<unknown>(null)
  const run = async (fn: () => Promise<void>) => {
    setBusy(true)
    setError(null)
    try {
      await fn()
    } catch (e) {
      setError(e)
    } finally {
      setBusy(false)
    }
  }
  return { busy, error, run }
}

/** Several people share the phone or address (a family): who is signing in, among those only. */
function Choose({ people, onDone }: { people: { id: string; name: string }[]; onDone: () => Promise<void> }) {
  const s = useStyles()
  const { busy, error, run } = useRun()
  return (
    <>
      <p style={{ margin: 0 }}>More than one person uses this. Who is signing in?</p>
      <ErrorBar error={error} />
      <div className={s.people}>
        {people.map((p) => (
          <Button key={p.id} size="large" disabled={busy} onClick={() => void run(async () => {
            await post('/my-api/auth/choose', { member_id: p.id })
            await onDone()
          })}>{p.name}</Button>
        ))}
      </div>
    </>
  )
}

/**
 * Members sign in with a code by SMS, a link by e-mail, their password or a passkey (owner, 2026-12-11). Anyone on the
 * church's register with that phone or address on their record can; nobody learns from the answer who is on it.
 */
export function MemberSignIn({ info, dark, onDone }: { info: Info; dark: boolean; onDone: () => Promise<void> }) {
  const s = useStyles()
  const { busy, error, run } = useRun()
  const [to, setTo] = useState('')
  const [mode, setMode] = useState<'send' | 'code' | 'email' | 'password' | 'choose'>('send')
  const [note, setNote] = useState('')
  const [code, setCode] = useState('')
  const [password, setPassword] = useState('')
  const [remember, setRemember] = useState(true)
  const [people, setPeople] = useState<{ id: string; name: string }[]>([])
  const email = to.includes('@')

  const after = async (r: SignInStep) => {
    if (r.step === 'choose') {
      setPeople(r.people)
      setMode('choose')
    } else await onDone()
  }
  const send = () => run(async () => {
    const r = await post<{ by: 'sms' | 'email'; message: string }>('/my-api/auth/send', { to: to.trim() })
    setNote(r.message)
    setMode(r.by === 'sms' ? 'code' : 'email')
  })
  const restart = () => { setMode('send'); setCode(''); setPassword(''); setNote('') }

  return (
    <MemberFrame info={info} dark={dark}>
      <ErrorBar error={error} />
      {mode === 'choose' && <Choose people={people} onDone={onDone} />}
      {mode === 'send' && (
        <>
          <form onSubmit={(e) => { e.preventDefault(); void send() }} style={{ display: 'contents' }}>
            <Field label={info.sms ? 'Your phone number or e-mail address' : 'Your e-mail address'} required
              hint="The one the church has on your record.">
              <Input value={to} onChange={(_, d) => setTo(d.value)} autoComplete="username webauthn" inputMode={info.sms ? 'text' : 'email'} autoFocus />
            </Field>
            <Button type="submit" appearance="primary" disabled={busy || !to.trim() || (!info.sms && !email)}>
              {email || !info.sms ? 'Send me a sign-in link' : 'Send me a code'}
            </Button>
          </form>
          <Link onClick={() => setMode('password')}>Use my password instead</Link>
          {passkeysWork() && (
            <>
              <div className={s.or}>or</div>
              <Button icon={<KeyMultipleRegular />} disabled={busy} onClick={() => void run(async () => {
                const options = await get<Record<string, unknown>>('/my-api/auth/passkey/options')
                // eslint-disable-next-line @typescript-eslint/no-explicit-any
                const answer = await startAuthentication({ optionsJSON: options as any })
                await after(await post<SignInStep>('/my-api/auth/passkey', { start_authentication_response: JSON.stringify(answer), remember: true }))
              })}>Sign in with a passkey</Button>
            </>
          )}
          <p className={s.muted}>New to the church, or your number has changed? Ask the church office to put it on your record.</p>
        </>
      )}
      {mode === 'code' && (
        <>
          <p style={{ margin: 0 }}>{note}</p>
          <form onSubmit={(e) => { e.preventDefault(); void run(async () => after(await post<SignInStep>('/my-api/auth/code', { code: code.trim() }))) }}
            style={{ display: 'contents' }}>
            <Field label="Code" required>
              <Input value={code} onChange={(_, d) => setCode(d.value)} autoComplete="one-time-code" inputMode="numeric" autoFocus />
            </Field>
            <Button type="submit" appearance="primary" disabled={busy || code.trim().length < 6}>Continue</Button>
          </form>
          <Link onClick={() => void send()}>Send me a new code</Link>
          <Link onClick={restart}>Start again</Link>
        </>
      )}
      {mode === 'email' && (
        <>
          <MessageBar intent="success"><MessageBarBody>{note}</MessageBarBody></MessageBar>
          <p className={s.muted}>Open the link on this phone or computer. Nothing there? Look in the junk folder, or start again.</p>
          <Link onClick={restart}>Start again</Link>
        </>
      )}
      {mode === 'password' && (
        <>
          <form onSubmit={(e) => { e.preventDefault(); void run(async () => after(await post<SignInStep>('/my-api/auth/password', { to: to.trim(), password, remember }))) }}
            style={{ display: 'contents' }}>
            <Field label="Your phone number or e-mail address" required>
              <Input value={to} onChange={(_, d) => setTo(d.value)} autoComplete="username" autoFocus />
            </Field>
            <Field label="Password" required>
              <Input type="password" value={password} onChange={(_, d) => setPassword(d.value)} autoComplete="current-password" />
            </Field>
            <Checkbox checked={remember} onChange={(_, d) => setRemember(!!d.checked)} label="Keep me signed in on this phone" />
            <Button type="submit" appearance="primary" disabled={busy || !to.trim() || !password}>Sign in</Button>
          </form>
          <Link onClick={restart}>{info.sms ? 'Send me a code instead' : 'Send me a link instead'}</Link>
          <p className={s.muted}>No password yet? Sign in with a code or link, then choose one under Settings.</p>
        </>
      )}
    </MemberFrame>
  )
}

/** Links work once; React runs effects twice while developing, so the page remembers it has used this one. */
const usedLinks = new Set<string>()

/** The page an e-mailed sign-in link opens (/my/sign-in/link?token=…). */
export function LinkSignIn({ info, dark, onDone }: { info: Info; dark: boolean; onDone: () => Promise<void> }) {
  const token = useQuery().get('token') ?? ''
  const [error, setError] = useState<unknown>(token ? null : new Error('This sign-in link is not complete. Ask for a new one.'))
  const [people, setPeople] = useState<{ id: string; name: string }[] | null>(null)
  const done = async () => {
    go('/')
    await onDone()
  }
  useEffect(() => {
    if (!token || usedLinks.has(token)) return
    usedLinks.add(token)
    post<SignInStep>('/my-api/auth/link', { token }).then((r) => (r.step === 'choose' ? setPeople(r.people) : done())).catch(setError)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [token])
  return (
    <MemberFrame info={info} dark={dark}>
      <ErrorBar error={error} />
      {people ? <Choose people={people} onDone={done} /> : !error && <p style={{ margin: 0 }}>Signing you in…</p>}
      {Boolean(error) && <Button appearance="primary" onClick={() => go('/')}>Back to sign-in</Button>}
    </MemberFrame>
  )
}
