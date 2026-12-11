import { Button, Field, Input, MessageBar, MessageBarBody, Switch, makeStyles, tokens } from '@fluentui/react-components'
import { startRegistration } from '@simplewebauthn/browser'
import { useEffect, useState } from 'react'
import { api, get, post, put } from '../api'
import { ErrorBar } from '../components/ui'
import { useCard } from './Frame'
import { currentSubscription, pushSupported, turnOff, turnOn } from './push'
import type { Me, MemberPasskey } from './types'

const useStyles = makeStyles({
  h: { margin: 0, fontSize: tokens.fontSizeBase400, fontWeight: tokens.fontWeightSemibold },
  muted: { margin: 0, color: tokens.colorNeutralForeground3 },
  row: { display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: tokens.spacingHorizontalS },
  list: { margin: 0, padding: 0, listStyle: 'none', display: 'flex', flexDirection: 'column', gap: tokens.spacingVerticalS },
})

export const passkeysWork = () => typeof window !== 'undefined' && 'PublicKeyCredential' in window

/** Add a passkey: the phone's fingerprint or face unlock signs the member in next time, with no code. */
export async function addPasskey(name: string): Promise<void> {
  const options = await get<Record<string, unknown>>('/my-api/account/passkeys/options')
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const answer = await startRegistration({ optionsJSON: options as any })
  await post('/my-api/account/passkeys', { name, passkey: JSON.stringify(answer) })
}

export function Notifications() {
  const s = useStyles()
  const card = useCard()
  const [on, setOn] = useState<boolean | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<unknown>(null)
  useEffect(() => { void currentSubscription().then((x) => setOn(Boolean(x))).catch(() => setOn(false)) }, [])
  const change = async (want: boolean) => {
    setBusy(true)
    setError(null)
    try {
      await (want ? turnOn() : turnOff())
      setOn(want)
    } catch (e) {
      setError(e)
    } finally {
      setBusy(false)
    }
  }
  return (
    <section className={card} aria-label="Notifications">
      <h2 className={s.h}>Notifications</h2>
      {!pushSupported() ? (
        <p className={s.muted}>This browser cannot show notifications. On an iPhone, add this app to your home screen first (Share, then Add to Home Screen), and open it from there.</p>
      ) : (
        <>
          <ErrorBar error={error} />
          <Switch checked={Boolean(on)} disabled={busy || on === null} onChange={(_, d) => void change(d.checked)}
            label="Show the church's notifications on this phone" />
        </>
      )}
    </section>
  )
}

function Password({ me, onChanged }: { me: Me; onChanged: () => void }) {
  const s = useStyles()
  const card = useCard()
  const [current, setCurrent] = useState('')
  const [password, setPassword] = useState('')
  const [again, setAgain] = useState('')
  const [busy, setBusy] = useState(false)
  const [done, setDone] = useState(false)
  const [error, setError] = useState<unknown>(null)
  const save = async () => {
    setBusy(true)
    setError(null)
    try {
      await put('/my-api/account/password', { current: me.has_password ? current : null, password, password_confirmation: again })
      setCurrent('')
      setPassword('')
      setAgain('')
      setDone(true)
      onChanged()
    } catch (e) {
      setError(e)
    } finally {
      setBusy(false)
    }
  }
  return (
    <section className={card} aria-label="Password">
      <h2 className={s.h}>{me.has_password ? 'Change your password' : 'Choose a password'}</h2>
      {!me.has_password && <p className={s.muted}>Optional: sign in with your phone number or e-mail and a password, without waiting for a code.</p>}
      {done && <MessageBar intent="success"><MessageBarBody>Saved.</MessageBarBody></MessageBar>}
      <ErrorBar error={error} />
      <form onSubmit={(e) => { e.preventDefault(); void save() }} style={{ display: 'contents' }}>
        {me.has_password && (
          <Field label="Current password" required>
            <Input type="password" value={current} onChange={(_, d) => setCurrent(d.value)} autoComplete="current-password" />
          </Field>
        )}
        <Field label="New password" required hint="At least 12 characters, mixing letters with numbers or symbols.">
          <Input type="password" value={password} onChange={(_, d) => setPassword(d.value)} autoComplete="new-password" />
        </Field>
        <Field label="New password again" required>
          <Input type="password" value={again} onChange={(_, d) => setAgain(d.value)} autoComplete="new-password" />
        </Field>
        <Button type="submit" appearance="primary" disabled={busy || !password || password !== again || (me.has_password && !current)}>Save password</Button>
      </form>
    </section>
  )
}

function Passkeys({ onChanged }: { onChanged: () => void }) {
  const s = useStyles()
  const card = useCard()
  const [rows, setRows] = useState<MemberPasskey[] | null>(null)
  const [name, setName] = useState('My phone')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<unknown>(null)
  const load = () => get<MemberPasskey[]>('/my-api/account/passkeys').then(setRows).catch(setError)
  useEffect(() => { void load() }, [])
  const run = async (fn: () => Promise<void>) => {
    setBusy(true)
    setError(null)
    try {
      await fn()
      await load()
      onChanged()
    } catch (e) {
      setError(e)
    } finally {
      setBusy(false)
    }
  }
  return (
    <section className={card} aria-label="Passkeys">
      <h2 className={s.h}>Passkeys</h2>
      <p className={s.muted}>A passkey lets your phone's fingerprint or face unlock sign you in, with no code or password.</p>
      <ErrorBar error={error} />
      {rows && rows.length > 0 && (
        <ul className={s.list}>
          {rows.map((p) => (
            <li key={p.id} className={s.row}>
              <span>{p.name}</span>
              <Button size="small" disabled={busy} onClick={() => void run(() => api('DELETE', `/my-api/account/passkeys/${p.id}`))}>Remove</Button>
            </li>
          ))}
        </ul>
      )}
      {passkeysWork() ? (
        <form onSubmit={(e) => { e.preventDefault(); void run(() => addPasskey(name.trim())) }} style={{ display: 'contents' }}>
          <Field label="Name for this passkey">
            <Input value={name} onChange={(_, d) => setName(d.value)} />
          </Field>
          <Button type="submit" disabled={busy || !name.trim()}>Add a passkey</Button>
        </form>
      ) : <p className={s.muted}>This browser cannot make passkeys.</p>}
    </section>
  )
}

export function SettingsPage({ me, onChanged, onSignOut }: { me: Me; onChanged: () => void; onSignOut: () => void }) {
  const card = useCard()
  return (
    <>
      <Notifications />
      <Password me={me} onChanged={onChanged} />
      <Passkeys onChanged={onChanged} />
      <section className={card} aria-label="Sign out">
        <Button onClick={() => void post('/my-api/auth/sign-out').finally(onSignOut)}>Sign out</Button>
      </section>
    </>
  )
}
