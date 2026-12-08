import { Button, MessageBar, MessageBarActions, MessageBarBody } from '@fluentui/react-components'
import { useEffect, useState } from 'react'
import { get } from '../api'
import { PageHeader, useUi } from '../components/ui'
import { go } from '../router'
import { useSession } from '../session'

export function Home() {
  const ui = useUi()
  const { me, access } = useSession()
  const [setupDone, setSetupDone] = useState<boolean | null>(null)
  useEffect(() => {
    if ((access?.rank ?? 0) >= 80) void get<{ completed_at: string | null }>('/api/setup').then((s) => setSetupDone(!!s.completed_at)).catch(() => undefined)
  }, [access])

  return (
    <div className={ui.page}>
      <PageHeader title={`Welcome, ${me?.name.split(' ')[0] ?? ''}`} intro="Members, attendance, care, events and messages arrive in the next parts. For now you can set up the church, its structure, departments and staff." />
      {setupDone === false && (
        <MessageBar intent="info">
          <MessageBarBody>The church's set-up is not finished yet.</MessageBarBody>
          <MessageBarActions><Button onClick={() => go('/setup')}>Continue the set-up</Button></MessageBarActions>
        </MessageBar>
      )}
      <div className={ui.card}>
        <h2 style={{ marginTop: 0 }}>Your roles</h2>
        {me?.roles.length ? (
          <ul>{me.roles.map((r, i) => <li key={i}>{r.name}: {r.group ?? (r.department ? `${r.department}, ${r.at}` : r.at)}</li>)}</ul>
        ) : <p>You have no role yet. Ask your administrator.</p>}
      </div>
    </div>
  )
}
