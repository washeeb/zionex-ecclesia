import { Badge, Link, Text, tokens } from '@fluentui/react-components'
import { CalendarStarRegular } from '@fluentui/react-icons'
import {
  PortalBoard, Reminders, Tiles, greeting, href, linkClick, normalize, useLoad, type PanelDef, type PortalLayout, type Reminder,
} from '@washeeb/zionex-office-ui'
import { get } from '../api'
import { ECCLESIA } from '../brand'
import { useSession } from '../session'

type PortalData = { reminders: Reminder[]; figures: { label: string; value: number; url: string | null }[] }

/** The panels a new person starts with, and where (the standard Church Portal). */
const STANDARD = [{ id: 'tiles', col: 0 }, { id: 'reminders', col: 1 }, { id: 'glance', col: 1 }, { id: 'roles', col: 2 }]
/** Shortcuts shown until the person chooses their own tiles: the first of these they may open. */
const FALLBACK = ['/structure', '/departments', '/staff', '/roles', '/church', '/audit', '/licence']

/** Today, as "Tuesday 8 December". (A church's own service days arrive with attendance; not every church meets on Sunday.) */
export function today(now = new Date()): string {
  return now.toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long' })
}

/**
 * The Church Portal: the ZionEX Business Portal in Ecclesia's variation. Shortcut tiles in stained glass, what waits
 * for the person, the church at a glance and their own roles, in panels they arrange; kept for them on the server.
 */
export function Home() {
  const { me, shell, setPrefs } = useSession()
  const { data } = useLoad(() => get<PortalData>('/api/portal'), [])
  if (!shell || !me) return null
  const layout: PortalLayout = normalize(shell.prefs.portal, STANDARD)
  const save = (l: PortalLayout | null) => void setPrefs({ portal: l })

  const panels: PanelDef[] = [
    { id: 'tiles', title: 'Shortcuts', render: () => <Tiles variation={ECCLESIA} menu={shell.menu} tiles={layout.tiles} fallback={FALLBACK} /> },
    { id: 'reminders', title: 'Waiting for you', render: () => <Reminders items={data?.reminders ?? []} empty="Nothing is waiting for you. Well done." /> },
    {
      id: 'glance', title: 'The church at a glance', render: () => (
        data?.figures.length ? (
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(120px, 1fr))', gap: 10 }}>
            {data.figures.map((f) => (
              <a key={f.label} href={f.url ? href(f.url) : undefined} onClick={(e) => f.url && linkClick(e, f.url)}
                style={{ padding: '10px 12px', borderRadius: tokens.borderRadiusLarge, border: `1px solid ${tokens.colorNeutralStroke2}`,
                  textDecoration: 'none', color: tokens.colorNeutralForeground1, borderTop: '3px solid var(--zx-s2)' }}>
                <Text size={200} block style={{ color: tokens.colorNeutralForeground3 }}>{f.label}</Text>
                <Text size={600} weight="bold" style={{ fontVariantNumeric: 'tabular-nums' }}>{f.value.toLocaleString('en-GB')}</Text>
              </a>
            ))}
          </div>
        ) : <Text style={{ color: tokens.colorNeutralForeground3 }}>{data ? 'Nothing to count where you serve yet.' : 'Loading…'}</Text>
      ),
    },
    {
      id: 'roles', title: 'Where you serve', render: () => (
        me.roles.length ? (
          <ul style={{ margin: 0, paddingInlineStart: 18, display: 'grid', gap: 4 }}>
            {me.roles.map((r, i) => <li key={i}><strong>{r.name}</strong>: {r.group ?? (r.department ? `${r.department}, ${r.at}` : r.at)}</li>)}
          </ul>
        ) : <Text>You have no role yet. Ask your administrator.</Text>
      ),
    },
  ]

  return (
    <PortalBoard variation={ECCLESIA} menu={shell.menu} panels={panels} layout={layout} onLayout={save}
      onChooseTiles={(tiles) => save({ ...layout, tiles })}
      sub={(
        <>
          <span>{greeting(me.name)}</span>
          <Badge appearance="tint" color="brand" icon={<CalendarStarRegular />}>{today()}</Badge>
          {shell.todo.count > 0 && <Link href={href('/todo')} onClick={(e) => linkClick(e, '/todo')}>{shell.todo.count} on your to-do list</Link>}
        </>
      )} />
  )
}
