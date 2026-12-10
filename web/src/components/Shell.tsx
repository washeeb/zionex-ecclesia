import { MenuItem, MessageBar, MessageBarActions, MessageBarBody, Button } from '@fluentui/react-components'
import { DarkThemeRegular, WeatherSunnyRegular } from '@fluentui/react-icons'
import {
  Bell, Calculator, ReportProblem, Shell as Frame, UserMenu, labelOf, rememberPage, watchIdle,
  type BellSource, type Page, type SearchAction, type SearchResult,
} from '@washeeb/zionex-office-ui'
import { useEffect, useMemo, useState, type ReactNode } from 'react'
import { ApiError, SIGNED_OUT, api, post, quietly } from '../api'
import { ZOE } from '../brand'
import { go, usePath } from '../router'
import { useSession } from '../session'
import { setSheetChurch } from './sheet'

type Note = { id: string; read: boolean; at: string; title: string; body?: string | null; url?: string | null }

/** Pages outside the menu still have a name, for Recent pages. */
const OTHER: Record<string, string> = { '/': 'Church Portal', '/todo': 'To-do', '/account': 'My account' }

/**
 * Zoe's frame: the ZionEX back office in Zoe's variation. The church's own name and logo lead, with
 * "Powered by ZionEX Zoe" under them; the menu across the top or at the side; search (Ctrl+K), Create, To-do,
 * Recent and Favourites; the calculator, the bell and the person's menu with Report a problem.
 */
export function Shell({ dark, children }: { dark: boolean; children: ReactNode }) {
  const path = usePath()
  const { me, shell, licence, refresh, refreshShell, setPrefs, toggleFavourite } = useSession()
  const [reporting, setReporting] = useState(false)

  const label = shell ? (labelOf(shell.menu, path) ?? OTHER[path] ?? null) : null
  const page: Page | null = label && !OTHER[path] ? { url: path, label } : null
  useEffect(() => { if (label) rememberPage(path, label) }, [path, label])
  useEffect(() => { if (shell) setSheetChurch(shell.church.name, shell.church.code) }, [shell])
  useEffect(() => { document.title = `${label ? `${label} · ` : ''}${shell?.church.short_name || shell?.church.name || 'ZionEX Zoe'}` }, [label, shell])

  const signOut = () => void post('/auth/sign-out').then(() => { window.history.replaceState({}, '', '/app/'); return refresh() })

  // Support and IT accounts: signed out after the quiet spell the server sets (the server checks too).
  const idle = shell?.idle_minutes ?? 0
  useEffect(() => (idle > 0 ? watchIdle(idle, () => void post('/auth/sign-out').catch(() => undefined).finally(() => {
    window.dispatchEvent(new CustomEvent(SIGNED_OUT, { detail: `You were signed out after ${idle} minutes without use. Sign in again to carry on.` }))
  })) : undefined), [idle])

  // The bell asks quietly (a lost connection is said once, not on every check).
  const bell = useMemo<BellSource>(() => {
    const notes = () => quietly<{ unread: number; items: Note[] }>('/api/notifications')
    return {
      count: () => notes().then((n) => n.unread),
      list: () => notes().then((n) => n.items.map((i) => ({ id: i.id, title: i.title, body: i.body ?? null, url: i.url ?? null, at: i.at, read: i.read }))),
      read: (id) => post('/api/notifications/read', { id }).then(() => refreshShell()),
      readAll: () => post('/api/notifications/read').then(() => refreshShell()),
    }
  }, [refreshShell])

  const searchRecords = useMemo(() => async (q: string, signal: AbortSignal): Promise<SearchResult[]> => {
    if (signal.aborted) return []
    const r = await api<{ results: SearchResult[] }>('GET', `/api/search?q=${encodeURIComponent(q)}`, undefined, true)
    return r.results
  }, [])

  const appearance = shell?.prefs.appearance ?? 'system'
  const searchActions: SearchAction[] = [
    { label: 'Report a problem', hint: 'Tell SyncLytics support, with a picture of the screen', words: ['help', 'bug', 'support'], run: () => setReporting(true) },
    { label: shell?.prefs.look === 'top' ? 'Put the menu at the side' : 'Put the menu across the top', words: ['look', 'layout', 'menu'],
      run: () => void setPrefs({ look: shell?.prefs.look === 'top' ? 'side' : 'top' }) },
    { label: dark ? 'Switch to light' : 'Switch to dark', words: ['theme', 'appearance', 'night', 'light', 'dark'],
      run: () => void setPrefs({ appearance: dark ? 'light' : 'dark' }) },
    { label: 'My account', hint: 'Password, second step, passkeys', words: ['password', 'passkey', 'two-step'], run: () => go('/account') },
    { label: 'Sign out', run: signOut },
  ]

  if (!shell || !me) return null
  const role = me.roles[0]?.name ?? null
  const nextAppearance = appearance === 'system' ? (dark ? 'light' : 'dark') : appearance === 'dark' ? 'light' : 'dark'

  const banners = licence && licence.state !== 'active' && licence.message ? (
    <MessageBar intent={licence.read_only ? 'error' : 'warning'} layout="multiline" style={{ borderRadius: 0 }}>
      <MessageBarBody>{licence.message}{licence.read_only && ' Until then you can look but not change anything.'}</MessageBarBody>
      <MessageBarActions><Button size="small" onClick={() => go('/licence')}>Licence</Button></MessageBarActions>
    </MessageBar>
  ) : null

  return (
    <Frame variation={ZOE} look={shell.prefs.look} dark={dark} menu={shell.menu} path={path} page={page}
      org={{ name: shell.church.short_name || shell.church.name, logo: shell.church.has_logo ? '/api/church/logo' : null }}
      todo={shell.todo} favourites={shell.prefs.favourites} onFavourite={toggleFavourite}
      searchRecords={searchRecords} searchActions={searchActions} banners={banners}
      tools={(
        <>
          <Calculator />
          <Bell source={bell} />
          <UserMenu user={{ name: me.name, role }} look={shell.prefs.look} onLook={(look) => void setPrefs({ look })}
            onAccount={() => go('/account')} onReport={() => setReporting(true)} onSignOut={signOut}
            extra={(
              <MenuItem icon={nextAppearance === 'dark' ? <DarkThemeRegular /> : <WeatherSunnyRegular />}
                onClick={() => void setPrefs({ appearance: nextAppearance })}>
                {nextAppearance === 'dark' ? 'Dark appearance' : 'Light appearance'}
              </MenuItem>
            )} />
        </>
      )}>
      {children}
      <ReportProblem open={reporting} onClose={() => setReporting(false)} canLetSupportConnect={shell.can_let_support_connect}
        send={async (form) => {
          try {
            const r = await api<{ message: string }>('POST', '/api/problem-reports', form)
            void refreshShell()
            return r.message
          } catch (e) {
            throw e instanceof ApiError ? e : new Error(String(e))
          }
        }} />
    </Frame>
  )
}
