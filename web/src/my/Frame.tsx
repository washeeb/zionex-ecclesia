import { makeStyles, mergeClasses, tokens } from '@fluentui/react-components'
import { CalendarRegular, GiftRegular, HomeRegular, MoreHorizontalRegular, VideoRegular } from '@fluentui/react-icons'
import type { ReactNode } from 'react'
import { go } from './nav'
import type { Info } from './types'

const useStyles = makeStyles({
  // A column the height of the window: the bar on top and the menu at the bottom sit outside the scrolling area,
  // so both touch the window's edges and nothing scrolls beneath them.
  root: { height: '100%', display: 'flex', flexDirection: 'column', backgroundColor: tokens.colorNeutralBackground2 },
  top: {
    flex: 'none', display: 'flex', alignItems: 'center', gap: tokens.spacingHorizontalM, paddingBlock: tokens.spacingVerticalM,
    paddingInline: tokens.spacingHorizontalL, paddingTop: `max(${tokens.spacingVerticalM}, env(safe-area-inset-top))`,
    backgroundColor: tokens.colorBrandBackground, color: tokens.colorNeutralForegroundOnBrand,
  },
  logo: { width: '32px', height: '32px', borderRadius: tokens.borderRadiusMedium, objectFit: 'contain', backgroundColor: tokens.colorNeutralBackground1 },
  church: { margin: 0, fontSize: tokens.fontSizeBase400, fontWeight: tokens.fontWeightSemibold, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' },
  main: { flex: 1, minHeight: 0, overflowY: 'auto' },
  content: {
    maxWidth: '640px', marginInline: 'auto', padding: tokens.spacingHorizontalL, display: 'flex', flexDirection: 'column', gap: tokens.spacingVerticalL,
    boxSizing: 'border-box',
  },
  menu: {
    flex: 'none', display: 'grid', gridTemplateColumns: 'repeat(5, 1fr)', backgroundColor: tokens.colorNeutralBackground1,
    borderTop: `1px solid ${tokens.colorNeutralStroke2}`, paddingBottom: 'env(safe-area-inset-bottom)',
  },
  item: {
    display: 'flex', flexDirection: 'column', alignItems: 'center', gap: '2px', paddingBlock: tokens.spacingVerticalS, border: 'none',
    background: 'none', color: tokens.colorNeutralForeground3, fontSize: tokens.fontSizeBase200, cursor: 'pointer', fontFamily: 'inherit',
    ':focus-visible': { outline: `2px solid ${tokens.colorStrokeFocus2}`, outlineOffset: '-2px' },
  },
  icon: { fontSize: '24px' },
  on: { color: tokens.colorBrandForeground1, fontWeight: tokens.fontWeightSemibold },
  card: {
    display: 'flex', flexDirection: 'column', gap: tokens.spacingVerticalM, padding: tokens.spacingHorizontalL, borderRadius: tokens.borderRadiusLarge,
    backgroundColor: tokens.colorNeutralBackground1, border: `1px solid ${tokens.colorNeutralStroke2}`, boxShadow: tokens.shadow2,
  },
})

/** A card on a member-app page: padding, and a border that shows in dark mode too. */
export function useCard(): string {
  return useStyles().card
}

// Five at most fit a phone: the rest are under More. `also`: the pages that light the item up too.
const PAGES = [
  { path: '/', label: 'Home', icon: HomeRegular, also: [] },
  { path: '/give', label: 'Give', icon: GiftRegular, also: ['/payment'] },
  { path: '/events', label: 'Events', icon: CalendarRegular, also: [] },
  { path: '/watch', label: 'Watch', icon: VideoRegular, also: ['/sermon'] },
  { path: '/more', label: 'More', icon: MoreHorizontalRegular, also: ['/profile', '/prayer', '/groups', '/settings'] },
]

export function Frame({ info, path, children }: { info: Info; path: string; children: ReactNode }) {
  const s = useStyles()
  return (
    <div className={s.root}>
      <header className={s.top}>
        {info.has_logo && <img className={s.logo} src="/api/church/logo" alt="" />}
        <p className={s.church}>{info.name}</p>
      </header>
      <main className={s.main}>
        <div className={s.content}>{children}</div>
      </main>
      <nav className={s.menu} aria-label="Member app">
        {PAGES.map((p) => {
          const Icon = p.icon
          const on = path === p.path || p.also.includes(path)
          return (
            <button key={p.path} type="button" className={mergeClasses(s.item, on && s.on)} aria-current={on ? 'page' : undefined} onClick={() => go(p.path)}>
              <Icon className={s.icon} aria-hidden />
              {p.label}
            </button>
          )
        })}
      </nav>
    </div>
  )
}
