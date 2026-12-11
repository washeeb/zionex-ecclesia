import { makeStyles, tokens } from '@fluentui/react-components'
import { Loader } from '@washeeb/zionex-office-ui'
import { useEffect, useState } from 'react'
import { get } from '../api'
import { ZOE } from '../brand'
import { ErrorBar } from '../components/ui'
import { useCard } from './Frame'
import { day } from './money'
import type { MyGroups } from './types'

const useStyles = makeStyles({
  h: { margin: 0, fontSize: tokens.fontSizeBase400, fontWeight: tokens.fontWeightSemibold },
  muted: { margin: 0, color: tokens.colorNeutralForeground3 },
})

const KINDS: Record<string, string> = { cell: 'Home cell', fellowship: 'Fellowship', choir: 'Choir', team: 'Team', group: 'Group' }
const ROLES: Record<string, string> = { leader: 'Leader', assistant: 'Assistant leader', secretary: 'Secretary', member: 'Member' }

/** The groups and departments the member is in (part 11c). Joining or leaving goes through the leaders or the office. */
export function GroupsPage() {
  const s = useStyles()
  const card = useCard()
  const [g, setG] = useState<MyGroups | null>(null)
  const [error, setError] = useState<unknown>(null)
  useEffect(() => { get<MyGroups>('/my-api/groups').then(setG).catch(setError) }, [])
  if (!g) return error ? <ErrorBar error={error} /> : <Loader variation={ZOE} />
  if (g.groups.length === 0 && g.departments.length === 0) {
    return <section className={card}><p style={{ margin: 0 }}>You are not in a group yet. Speak to a leader or the church office to join one.</p></section>
  }
  return (
    <>
      {g.groups.map((x) => (
        <section key={x.id} className={card} aria-label={x.name}>
          <div>
            <h2 className={s.h}>{x.name}</h2>
            <p className={s.muted}>{KINDS[x.kind] ?? 'Group'}{x.place ? ` · ${x.place}` : ''}</p>
          </div>
          <p style={{ margin: 0 }}>You: {ROLES[x.role] ?? x.role}{x.since ? `, since ${day(x.since)}` : ''}</p>
          {x.leaders.length > 0 && <p style={{ margin: 0 }}>Led by {x.leaders.map((l) => l.role === 'leader' ? l.name : `${l.name} (assistant)`).join(', ')}</p>}
          {x.last_met && <p className={s.muted}>Last met {day(x.last_met)}</p>}
        </section>
      ))}
      {g.departments.length > 0 && (
        <section className={card} aria-label="Where you serve">
          <h2 className={s.h}>Where you serve</h2>
          {g.departments.map((d) => <p key={d.id} style={{ margin: 0 }}>{d.name}{d.place ? ` · ${d.place}` : ''} <span className={s.muted}>({ROLES[d.role] ?? d.role})</span></p>)}
        </section>
      )}
    </>
  )
}
