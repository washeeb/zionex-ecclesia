import { createContext, useCallback, useContext, useEffect, useState, type ReactNode } from 'react'
import { ApiError, get } from './api'
import type { Access, LicenceState, Me, PublicInfo } from './types'

type Session = {
  info: PublicInfo | null
  me: Me | null
  access: Access | null
  licence: LicenceState | null
  loading: boolean
  refresh: () => Promise<void>
  can: (permission: string) => boolean
  canChurchWide: (permission: string) => boolean
}

const Ctx = createContext<Session | null>(null)

export function SessionProvider({ children }: { children: ReactNode }) {
  const [info, setInfo] = useState<PublicInfo | null>(null)
  const [me, setMe] = useState<Me | null>(null)
  const [access, setAccess] = useState<Access | null>(null)
  const [licence, setLicence] = useState<LicenceState | null>(null)
  const [loading, setLoading] = useState(true)

  const refresh = useCallback(async () => {
    setInfo(await get<PublicInfo>('/api/public'))
    try {
      const m = await get<Me>('/auth/me')
      setMe(m)
      if (!m.must_set_up_two_step && !m.must_change_password) {
        const [a, l] = await Promise.all([get<Access>('/api/account/access'), get<LicenceState>('/api/licence')])
        setAccess(a)
        setLicence(l)
      } else {
        setAccess(null)
        setLicence(null)
      }
    } catch (e) {
      if (!(e instanceof ApiError) || e.status !== 401) throw e
      setMe(null)
      setAccess(null)
      setLicence(null)
    } finally {
      setLoading(false)
    }
  }, [])

  useEffect(() => {
    void refresh()
  }, [refresh])

  const can = useCallback((p: string) => !!access?.permissions.includes(p), [access])
  const canChurchWide = useCallback((p: string) => !!access?.church_wide.includes(p), [access])

  return <Ctx.Provider value={{ info, me, access, licence, loading, refresh, can, canChurchWide }}>{children}</Ctx.Provider>
}

export function useSession(): Session {
  const s = useContext(Ctx)
  if (!s) throw new Error('useSession outside SessionProvider')
  return s
}
