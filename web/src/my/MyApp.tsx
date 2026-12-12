import '@washeeb/zionex-office-ui/styles.css'
import { Button, MessageBar, MessageBarBody, makeStyles, tokens } from '@fluentui/react-components'
import { Loader, ZionexProvider, useDark } from '@washeeb/zionex-office-ui'
import { useCallback, useEffect, useState } from 'react'
import { ApiError, get } from '../api'
import { ZOE } from '../brand'
import { ErrorBar } from '../components/ui'
import { EventsPage } from './Events'
import { Frame, useCard } from './Frame'
import { GivePage, PaymentPage } from './Give'
import { GroupsPage } from './Groups'
import { MorePage } from './More'
import { go, usePath } from './nav'
import { PrayerPage } from './Prayer'
import { ProfilePage, loadProfile } from './Profile'
import { currentSubscription, pushSupported, registerWorker } from './push'
import { Notifications, SettingsPage, addPasskey, passkeysWork } from './Settings'
import { LinkSignIn, MemberFrame, MemberSignIn } from './SignIn'
import type { Info, Me, Profile } from './types'
import { SermonPage, WatchPage } from './Watch'

const useStyles = makeStyles({
  centred: { height: '100%', display: 'grid', placeItems: 'center' },
  hello: { margin: 0, fontSize: tokens.fontSizeHero700, lineHeight: tokens.lineHeightHero700, fontWeight: tokens.fontWeightSemibold },
  h: { margin: 0, fontSize: tokens.fontSizeBase400, fontWeight: tokens.fontWeightSemibold },
  muted: { margin: 0, color: tokens.colorNeutralForeground3 },
})

function Home({ me, onChanged }: { me: Me; onChanged: () => void }) {
  const s = useStyles()
  const card = useCard()
  const [pushOn, setPushOn] = useState(true)
  const [error, setError] = useState<unknown>(null)
  useEffect(() => { void currentSubscription().then((x) => setPushOn(Boolean(x))).catch(() => undefined) }, [])
  return (
    <>
      <div>
        <h1 className={s.hello}>Hello, {me.first_name}</h1>
        <p className={s.muted}>Member number {me.number}</p>
      </div>
      <section className={card} aria-label="Your details">
        <h2 className={s.h}>Your details</h2>
        <p className={s.muted}>See what the church has on record for you and your children, and ask for a change.</p>
        <Button appearance="primary" onClick={() => go('/profile')}>Open my details</Button>
      </section>
      {me.passkeys === 0 && passkeysWork() && (
        <section className={card} aria-label="Sign in faster">
          <h2 className={s.h}>Sign in faster next time</h2>
          <p className={s.muted}>Add a passkey: your phone's fingerprint or face unlock signs you in, with no code.</p>
          <ErrorBar error={error} />
          <Button onClick={() => void addPasskey('My phone').then(onChanged).catch(setError)}>Add a passkey</Button>
        </section>
      )}
      {!pushOn && pushSupported() && <Notifications />}
    </>
  )
}

function ProfileScreen() {
  const [profile, setProfile] = useState<Profile | null>(null)
  const [error, setError] = useState<unknown>(null)
  const load = useCallback(() => { loadProfile().then(setProfile).catch(setError) }, [])
  useEffect(load, [load])
  if (error) return <ErrorBar error={error} />
  return profile ? <ProfilePage profile={profile} reload={load} /> : <Loader variation={ZOE} />
}

function Screens({ dark }: { dark: boolean }) {
  const s = useStyles()
  const path = usePath()
  // undefined: still asking; null: the member app is not turned on (info) or nobody is signed in (me).
  const [info, setInfo] = useState<Info | null | undefined>(undefined)
  const [me, setMe] = useState<Me | null | undefined>(undefined)
  const [error, setError] = useState<unknown>(null)

  const refresh = useCallback(async () => {
    try {
      setMe(await get<Me>('/my-api/auth/me'))
    } catch (e) {
      if (e instanceof ApiError && e.status === 401) setMe(null)
      else setError(e)
    }
  }, [])

  useEffect(() => {
    void registerWorker()
    get<Info>('/my-api/info').then((i) => { setInfo(i); void refresh() }).catch((e) => {
      if (e instanceof ApiError && e.status === 404) setInfo(null)
      else setError(e)
    })
  }, [refresh])

  if (error) return <MemberFrame info={info ?? null} dark={dark}><ErrorBar error={error} /><Button onClick={() => window.location.reload()}>Try again</Button></MemberFrame>
  if (info === undefined || (info && me === undefined)) return <div className={s.centred}><Loader variation={ZOE} /></div>
  if (info === null) {
    return (
      <MemberFrame info={null} dark={dark}>
        <MessageBar intent="info"><MessageBarBody>The member app is not turned on for this church yet. Ask the church office about it.</MessageBarBody></MessageBar>
      </MemberFrame>
    )
  }
  if (path === '/sign-in/link') return <LinkSignIn info={info} dark={dark} onDone={refresh} />
  if (!me) return <MemberSignIn info={info} dark={dark} onDone={refresh} />
  return (
    <Frame info={info} path={path}>
      {path === '/profile' ? <ProfileScreen />
        : path === '/give' ? <GivePage />
        : path === '/payment' ? <PaymentPage />
        : path === '/events' ? <EventsPage />
        : path === '/watch' ? <WatchPage />
        : path === '/sermon' ? <SermonPage />
        : path === '/prayer' ? <PrayerPage />
        : path === '/groups' ? <GroupsPage />
        : path === '/more' ? <MorePage />
        : path === '/settings' ? <SettingsPage me={me} onChanged={() => void refresh()} onSignOut={() => { go('/'); setMe(null) }} />
        : <Home me={me} onChanged={() => void refresh()} />}
    </Frame>
  )
}

/** The member app (part 11, paid extra): the church's own app for its members, at /my/. */
export function MyApp() {
  const dark = useDark('system')
  return (
    <ZionexProvider variation={ZOE} dark={dark}>
      <Screens dark={dark} />
    </ZionexProvider>
  )
}
