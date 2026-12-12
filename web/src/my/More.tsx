import { makeStyles, tokens } from '@fluentui/react-components'
import { ChevronRightRegular, HandOpenHeartRegular, PeopleCommunityRegular, PersonRegular, SettingsRegular } from '@fluentui/react-icons'
import { useCard } from './Frame'
import { go } from './nav'

const useStyles = makeStyles({
  list: { margin: 0, padding: 0, listStyle: 'none' },
  item: {
    border: 'none', background: 'none', padding: 0, margin: 0, font: 'inherit', color: 'inherit', textAlign: 'left', boxSizing: 'border-box', width: '100%', cursor: 'pointer', display: 'flex', alignItems: 'center', gap: tokens.spacingHorizontalM,
    paddingTop: tokens.spacingVerticalM, paddingBottom: tokens.spacingVerticalM, borderBottom: `1px solid ${tokens.colorNeutralStroke2}`,
    ':focus-visible': { outline: `2px solid ${tokens.colorStrokeFocus2}` },
  },
  last: { borderBottom: 'none' },
  icon: { fontSize: '24px', color: tokens.colorBrandForeground1 },
  text: { flex: 1, display: 'flex', flexDirection: 'column' },
  muted: { color: tokens.colorNeutralForeground3, fontSize: tokens.fontSizeBase200 },
})

export const MORE = [
  { path: '/profile', label: 'My details', hint: 'What the church has on record, and your children', icon: PersonRegular },
  { path: '/prayer', label: 'Prayer requests', hint: 'Ask the pastors or the church to pray', icon: HandOpenHeartRegular },
  { path: '/groups', label: 'My groups', hint: 'Your cell, fellowship and where you serve', icon: PeopleCommunityRegular },
  { path: '/settings', label: 'Settings', hint: 'Notifications, password, passkeys, signing out', icon: SettingsRegular },
]

export function MorePage() {
  const s = useStyles()
  const card = useCard()
  return (
    <section className={card} aria-label="More">
      <ul className={s.list}>
        {MORE.map((m, i) => {
          const Icon = m.icon
          return (
            <li key={m.path}>
              <button type="button" className={`${s.item} ${i === MORE.length - 1 ? s.last : ''}`} onClick={() => go(m.path)}>
                <Icon className={s.icon} aria-hidden />
                <span className={s.text}><strong>{m.label}</strong><span className={s.muted}>{m.hint}</span></span>
                <ChevronRightRegular aria-hidden />
              </button>
            </li>
          )
        })}
      </ul>
    </section>
  )
}
