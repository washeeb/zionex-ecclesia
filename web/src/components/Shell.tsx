import {
  Badge, Button, Menu, MenuItem, MenuList, MenuPopover, MenuTrigger, MessageBar, MessageBarBody, Popover, PopoverSurface, PopoverTrigger,
  makeStyles, mergeClasses, tokens,
} from '@fluentui/react-components'
import {
  AlertRegular, BuildingMultipleRegular, DocumentSearchRegular, HomeRegular, KeyRegular, PeopleTeamRegular, PersonCircleRegular,
  PersonRegular, ShieldKeyholeRegular, SettingsRegular, WandRegular, BuildingRegular,
} from '@fluentui/react-icons'
import { useCallback, useEffect, useState, type JSX, type ReactNode } from 'react'
import { get, post } from '../api'
import { go, usePath } from '../router'
import { useSession } from '../session'
import { colours } from '../theme'

const useStyles = makeStyles({
  // Top bar and menu sit outside the scrolling area, so nothing is pinned inside a padded scroller.
  root: { display: 'grid', gridTemplateRows: '56px minmax(0, 1fr)', gridTemplateColumns: '240px minmax(0, 1fr)', height: '100%',
    '@media (max-width: 760px)': { gridTemplateColumns: 'minmax(0, 1fr)', gridTemplateRows: '56px auto minmax(0, 1fr)' } },
  top: { gridColumn: '1 / -1', display: 'flex', alignItems: 'center', gap: tokens.spacingHorizontalM, padding: `0 ${tokens.spacingHorizontalL}`,
    backgroundColor: colours.navy, color: '#fff' },
  logo: { width: '32px', height: '32px', objectFit: 'contain', borderRadius: tokens.borderRadiusSmall, backgroundColor: '#fff' },
  church: { fontWeight: tokens.fontWeightSemibold, whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' },
  product: { color: colours.gold, fontSize: tokens.fontSizeBase200, whiteSpace: 'nowrap' },
  grow: { flexGrow: 1 },
  topButton: { color: '#fff', minWidth: 'auto' },
  nav: { borderRight: `1px solid ${tokens.colorNeutralStroke2}`, backgroundColor: tokens.colorNeutralBackground2, padding: tokens.spacingVerticalS,
    overflowY: 'auto', display: 'flex', flexDirection: 'column', gap: '2px',
    '@media (max-width: 760px)': { flexDirection: 'row', overflowX: 'auto', borderRight: 'none', borderBottom: `1px solid ${tokens.colorNeutralStroke2}` } },
  item: { justifyContent: 'flex-start', whiteSpace: 'nowrap' },
  active: { backgroundColor: tokens.colorBrandBackground2, color: tokens.colorBrandForeground1, fontWeight: tokens.fontWeightSemibold },
  main: { overflowY: 'auto', padding: tokens.spacingHorizontalXXL, backgroundColor: tokens.colorNeutralBackground3,
    '@media (max-width: 760px)': { padding: tokens.spacingHorizontalL } },
  stack: { display: 'flex', flexDirection: 'column', gap: tokens.spacingVerticalL },
  bell: { width: '340px', maxHeight: '420px', overflowY: 'auto', padding: tokens.spacingHorizontalM, display: 'flex', flexDirection: 'column',
    gap: tokens.spacingVerticalS },
  note: { padding: tokens.spacingHorizontalS, borderRadius: tokens.borderRadiusMedium, border: `1px solid ${tokens.colorNeutralStroke2}` },
  unread: { borderLeft: `3px solid ${colours.gold}` },
})

type NavItem = { path: string; label: string; icon: JSX.Element; show: boolean }

export function Shell({ children }: { children: ReactNode }) {
  const s = useStyles()
  const path = usePath()
  const { info, me, access, licence, can, canChurchWide, refresh } = useSession()
  const items: NavItem[] = [
    { path: '/', label: 'Home', icon: <HomeRegular />, show: true },
    { path: '/setup', label: 'Set-up', icon: <WandRegular />, show: (access?.rank ?? 0) >= 80 },
    { path: '/church', label: 'Church details', icon: <BuildingRegular />, show: canChurchWide('church.manage') },
    { path: '/structure', label: 'Structure', icon: <BuildingMultipleRegular />, show: can('structure.view') || can('groups.view') },
    { path: '/departments', label: 'Departments & groups', icon: <PeopleTeamRegular />, show: can('departments.view') || can('groups.view') },
    { path: '/staff', label: 'Staff', icon: <PersonRegular />, show: can('staff.view') },
    { path: '/roles', label: 'Roles', icon: <ShieldKeyholeRegular />, show: can('staff.view') || can('roles.manage') },
    { path: '/licence', label: 'Licence', icon: <KeyRegular />, show: canChurchWide('licence.manage') },
    { path: '/audit', label: 'Audit trail', icon: <DocumentSearchRegular />, show: canChurchWide('audit.view') },
    { path: '/account', label: 'My account', icon: <SettingsRegular />, show: true },
  ]

  return (
    <div className={s.root}>
      <header className={s.top}>
        {info?.has_logo && <img className={s.logo} src="/api/church/logo" alt="" />}
        <div style={{ minWidth: 0 }}>
          <div className={s.church}>{info?.short_name || info?.name}</div>
          <div className={s.product}>{info?.product}</div>
        </div>
        <div className={s.grow} />
        <Bell />
        <Menu>
          <MenuTrigger disableButtonEnhancement>
            <Button appearance="transparent" className={s.topButton} icon={<PersonCircleRegular />} aria-label="My account">{me?.name}</Button>
          </MenuTrigger>
          <MenuPopover>
            <MenuList>
              <MenuItem onClick={() => go('/account')}>My account</MenuItem>
              <MenuItem onClick={() => void post('/auth/sign-out').then(() => { window.history.replaceState({}, '', '/app/'); return refresh() })}>Sign out</MenuItem>
            </MenuList>
          </MenuPopover>
        </Menu>
      </header>
      <nav className={s.nav} aria-label="Main menu">
        {items.filter((i) => i.show).map((i) => (
          <Button key={i.path} appearance="subtle" icon={i.icon} className={mergeClasses(s.item, path === i.path && s.active)}
            aria-current={path === i.path ? 'page' : undefined} onClick={() => go(i.path)}>{i.label}</Button>
        ))}
      </nav>
      <main className={s.main}>
        <div className={s.stack}>
          {licence && licence.state !== 'active' && licence.message && (
            <MessageBar intent={licence.read_only ? 'error' : 'warning'}>
              <MessageBarBody>{licence.message}{licence.read_only && ' Until then you can look but not change anything.'}</MessageBarBody>
            </MessageBar>
          )}
          {children}
        </div>
      </main>
    </div>
  )
}

type Note = { id: string; read: boolean; at: string; title: string; body: string }

function Bell() {
  const s = useStyles()
  const [bell, setBell] = useState<{ unread: number; items: Note[] }>({ unread: 0, items: [] })
  const load = useCallback(() => get<{ unread: number; items: Note[] }>('/api/notifications').then(setBell).catch(() => undefined), [])
  useEffect(() => {
    void load()
    const t = window.setInterval(() => void load(), 60_000)
    return () => window.clearInterval(t)
  }, [load])
  return (
    <Popover positioning="below-end" onOpenChange={(_, d) => { if (!d.open && bell.unread) void post<typeof bell>('/api/notifications/read').then(setBell) }}>
      <PopoverTrigger disableButtonEnhancement>
        <Button appearance="transparent" className={s.topButton} aria-label={`Notifications, ${bell.unread} unread`}
          icon={<span style={{ position: 'relative', display: 'inline-flex' }}><AlertRegular />{bell.unread > 0 &&
            <Badge size="extra-small" style={{ position: 'absolute', top: -4, right: -6, backgroundColor: colours.gold, color: colours.navy }}>{bell.unread}</Badge>}</span>} />
      </PopoverTrigger>
      <PopoverSurface>
        <div className={s.bell}>
          {bell.items.length === 0 && <p style={{ margin: 0 }}>Nothing new.</p>}
          {bell.items.map((n) => (
            <div key={n.id} className={mergeClasses(s.note, !n.read && s.unread)}>
              <strong>{n.title}</strong>
              <div>{n.body}</div>
              <small style={{ color: tokens.colorNeutralForeground3 }}>{new Date(n.at).toLocaleString()}</small>
            </div>
          ))}
        </div>
      </PopoverSurface>
    </Popover>
  )
}
