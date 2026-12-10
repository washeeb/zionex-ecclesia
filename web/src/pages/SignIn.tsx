import { Button, Checkbox, Field, Input, Link, MessageBar, MessageBarBody, makeStyles, Radio, RadioGroup, tokens } from '@fluentui/react-components'
import { AuthFrame, useDark } from '@washeeb/zionex-office-ui'
import { KeyMultipleRegular } from '@fluentui/react-icons'
import { startAuthentication } from '@simplewebauthn/browser'
import { useState, type ReactNode } from 'react'
import { get, post } from '../api'
import { ErrorBar } from '../components/ui'
import { useSession } from '../session'
import { ECCLESIA } from '../brand'

const useStyles = makeStyles({
  or: { textAlign: 'center', color: tokens.colorNeutralForeground3 },
})

/**
 * The page every signed-out or half-signed-in screen sits on: the ZionEX sign-in in Ecclesia's variation (the wine
 * band with the Ecclesia mark), the church's own name and logo on the card, "Powered by ZionEX Ecclesia" beneath.
 */
export function AuthCard({ children }: { children: ReactNode }) {
  const { info, signedOutBecause } = useSession()
  const dark = useDark()
  return (
    <AuthFrame variation={ECCLESIA} dark={dark} tagline="Church management"
      org={{ name: info?.name ?? 'Staff sign-in', logo: info?.has_logo ? '/api/church/logo' : null }}>
      {signedOutBecause && <MessageBar intent="info"><MessageBarBody>{signedOutBecause}</MessageBarBody></MessageBar>}
      {children}
    </AuthFrame>
  )
}

type Step = { step: 'signed_in' | 'two_step' | 'set_up_two_step' | 'change_password'; method?: string; methods?: string[] }

export function SignIn() {
  const s = useStyles()
  const { refresh } = useSession()
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [remember, setRemember] = useState(false)
  const [twoStep, setTwoStep] = useState<Step | null>(null)
  const [method, setMethod] = useState('app')
  const [code, setCode] = useState('')
  const [note, setNote] = useState<string | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [busy, setBusy] = useState(false)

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

  const signIn = () => run(async () => {
    const r = await post<Step>('/auth/sign-in', { email, password, remember })
    if (r.step === 'two_step') {
      setTwoStep(r)
      setMethod(r.method ?? 'app')
      if (r.method === 'signin_code') setNote('We sent you a code. It works once, for 10 minutes.')
    } else await refresh()
  })

  const confirm = () => run(async () => {
    await post('/auth/two-step', { method, code: code.trim() })
    await refresh()
  })

  const resend = () => run(async () => {
    const r = await post<{ sent_to: string }>('/auth/two-step/resend')
    setMethod('signin_code')
    setNote(`Code sent by ${r.sent_to}.`)
  })

  const passkey = () => run(async () => {
    const options = await get<Record<string, unknown>>('/auth/passkey/options')
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const answer = await startAuthentication({ optionsJSON: options as any })
    await post('/auth/passkey', { start_authentication_response: JSON.stringify(answer), remember })
    await refresh()
  })

  if (twoStep) {
    const methods = twoStep.methods ?? []
    return (
      <AuthCard>
        <p>Second step: prove it is you.</p>
        <ErrorBar error={error} />
        {note && <p>{note}</p>}
        <form onSubmit={(e) => { e.preventDefault(); void confirm() }} style={{ display: 'contents' }}>
          <RadioGroup value={method} onChange={(_, d) => setMethod(d.value)}>
            {methods.includes('app') && <Radio value="app" label="Code from my authenticator app" />}
            {methods.includes('app') && <Radio value="recovery" label="A recovery code" />}
            {methods.includes('signin_code') && <Radio value="signin_code" label="Code sent to me" />}
          </RadioGroup>
          <Field label={method === 'recovery' ? 'Recovery code' : 'Code'} required>
            <Input value={code} onChange={(_, d) => setCode(d.value)} autoComplete="one-time-code" inputMode={method === 'recovery' ? 'text' : 'numeric'} autoFocus />
          </Field>
          <Button type="submit" appearance="primary" disabled={busy || !code.trim()}>Continue</Button>
        </form>
        {methods.includes('signin_code') && <Link onClick={() => void resend()}>Send me a new code</Link>}
        <Link onClick={() => { setTwoStep(null); setCode(''); setNote(null) }}>Start again</Link>
      </AuthCard>
    )
  }

  return (
    <AuthCard>
      <ErrorBar error={error} />
      <form onSubmit={(e) => { e.preventDefault(); void signIn() }} style={{ display: 'contents' }}>
        <Field label="E-mail address" required>
          <Input type="email" value={email} onChange={(_, d) => setEmail(d.value)} autoComplete="username webauthn" autoFocus />
        </Field>
        <Field label="Password" required>
          <Input type="password" value={password} onChange={(_, d) => setPassword(d.value)} autoComplete="current-password" />
        </Field>
        <Checkbox checked={remember} onChange={(_, d) => setRemember(!!d.checked)} label="Keep me signed in on this device" />
        <Button type="submit" appearance="primary" disabled={busy || !email || !password}>Sign in</Button>
      </form>
      <div className={s.or}>or</div>
      <Button icon={<KeyMultipleRegular />} onClick={() => void passkey()} disabled={busy}>Sign in with a passkey</Button>
      <p style={{ margin: 0, color: tokens.colorNeutralForeground3 }}>Forgot your password? Ask your administrator to set a new one for you.</p>
    </AuthCard>
  )
}
