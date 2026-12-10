import type { Appearance, Look, Menu, Page, PortalLayout } from '@washeeb/zionex-office-ui'
import { createContext, useCallback, useContext, useEffect, useState, type ReactNode } from 'react'
import { ApiError, get, post, put, SIGNED_OUT } from './api'
import type { Access, LicenceState, Me, PublicInfo } from './types'

export type Prefs = { look: Look; appearance: Appearance; favourites: Page[]; portal: Partial<PortalLayout> | null }
export type ShellData = {
  church: { name: string; short_name: string | null; code: string; has_logo: boolean }
  menu: Menu
  prefs: Prefs
  todo: { count: number; url: string }
  can_let_support_connect: boolean
  idle_minutes: number
}

type Session = {
  info: PublicInfo | null
  me: Me | null
  access: Access | null
  licence: LicenceState | null
  shell: ShellData | null
  loading: boolean
  /** Why the person is looking at the sign-in page again (signed out after a quiet spell). */
  signedOutBecause: string | null
  refresh: () => Promise<void>
  /** The menu, to-do count and settings again (after a change that moves them). */
  refreshShell: () => Promise<void>
  can: (permission: string) => boolean
  canChurchWide: (permission: string) => boolean
  setPrefs: (changes: Partial<Omit<Prefs, 'favourites'>>) => Promise<void>
  toggleFavourite: (page: Page) => Promise<void>
}

const Ctx = createContext<Session | null>(null)

export function SessionProvider({ children }: { children: ReactNode }) {
  const [info, setInfo] = useState<PublicInfo | null>(null)
  const [me, setMe] = useState<Me | null>(null)
  const [access, setAccess] = useState<Access | null>(null)
  const [licence, setLicence] = useState<LicenceState | null>(null)
  const [shell, setShell] = useState<ShellData | null>(null)
  const [loading, setLoading] = useState(true)
  const [signedOutBecause, setSignedOutBecause] = useState<string | null>(null)

  const clear = () => {
    setMe(null)
    setAccess(null)
    setLicence(null)
    setShell(null)
  }

  const refresh = useCallback(async () => {
    setInfo(await get<PublicInfo>('/api/public'))
    try {
      const m = await get<Me>('/auth/me')
      setMe(m)
      if (!m.must_set_up_two_step && !m.must_change_password) {
        const [a, l, s] = await Promise.all([get<Access>('/api/account/access'), get<LicenceState>('/api/licence'), get<ShellData>('/api/shell')])
        setAccess(a)
        setLicence(l)
        setShell(s)
        setSignedOutBecause(null)
      } else {
        setAccess(null)
        setLicence(null)
        setShell(null)
      }
    } catch (e) {
      if (!(e instanceof ApiError) || e.status !== 401) throw e
      clear()
    } finally {
      setLoading(false)
    }
  }, [])

  const refreshShell = useCallback(async () => {
    setShell(await get<ShellData>('/api/shell'))
  }, [])

  useEffect(() => {
    void refresh()
  }, [refresh])

  // The server signed the person out after a quiet spell: back to the sign-in page, saying why.
  useEffect(() => {
    const on = (e: Event) => {
      setSignedOutBecause(String((e as CustomEvent).detail ?? 'You were signed out.'))
      clear()
    }
    window.addEventListener(SIGNED_OUT, on)
    return () => window.removeEventListener(SIGNED_OUT, on)
  }, [])

  const can = useCallback((p: string) => !!access?.permissions.includes(p), [access])
  const canChurchWide = useCallback((p: string) => !!access?.church_wide.includes(p), [access])

  const setPrefs = useCallback(async (changes: Partial<Omit<Prefs, 'favourites'>>) => {
    // Shown at once; the server keeps it for every computer the person uses.
    setShell((s) => (s ? { ...s, prefs: { ...s.prefs, ...changes } } : s))
    const saved = await put<Prefs>('/api/prefs', changes)
    setShell((s) => (s ? { ...s, prefs: saved } : s))
  }, [])

  const toggleFavourite = useCallback(async (page: Page) => {
    const saved = await post<Prefs>('/api/favourites', page)
    setShell((s) => (s ? { ...s, prefs: saved } : s))
  }, [])

  return (
    <Ctx.Provider value={{ info, me, access, licence, shell, loading, signedOutBecause, refresh, refreshShell, can, canChurchWide, setPrefs, toggleFavourite }}>
      {children}
    </Ctx.Provider>
  )
}

export function useSession(): Session {
  const s = useContext(Ctx)
  if (!s) throw new Error('useSession outside SessionProvider')
  return s
}
