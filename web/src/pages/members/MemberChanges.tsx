import { Button, Field, Textarea, makeStyles, tokens } from '@fluentui/react-components'
import { useLoad } from '@washeeb/zionex-office-ui'
import { useState } from 'react'
import { get, post } from '../../api'
import { ErrorBar, FormDialog, Loading, PageHeader, useUi } from '../../components/ui'
import { labelOf, shown } from '../../my/fields'
import { go } from '../../router'

type Asked = {
  id: string; asked_at: string
  member: { id: string; name: string; reference: string; unit: string }
  changes: { field: string; from: string | null; to: string | null }[]
}

const useStyles = makeStyles({
  head: { display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', gap: tokens.spacingHorizontalM, flexWrap: 'wrap' },
  table: { borderCollapse: 'collapse', width: '100%', marginBlock: tokens.spacingVerticalM, '& th, & td': { textAlign: 'start', padding: tokens.spacingVerticalXS, verticalAlign: 'top', overflowWrap: 'anywhere' } },
  from: { color: tokens.colorNeutralForeground3, textDecorationLine: 'line-through' },
})

/** Changes members asked for in the member app (part 11a): the office approves (the change is then made) or declines. */
export function MemberChangesPage() {
  const ui = useUi()
  const s = useStyles()
  const { data, loading, error, reload } = useLoad(() => get<Asked[]>('/api/member-changes'), [])
  const [busy, setBusy] = useState<string | null>(null)
  const [failed, setFailed] = useState<unknown>(null)
  const [declining, setDeclining] = useState<Asked | null>(null)
  const [reason, setReason] = useState('')
  const approve = async (a: Asked) => {
    setBusy(a.id)
    setFailed(null)
    try {
      await post(`/api/member-changes/${a.id}/approve`)
      reload()
    } catch (e) {
      setFailed(e)
    } finally {
      setBusy(null)
    }
  }
  return (
    <div className={ui.page}>
      <PageHeader title="Changes from the app"
        intro="Members asked to change their own details, or their children's, in the member app. Approve to make the change; decline with a reason the member sees." />
      <ErrorBar error={error ?? failed} />
      {loading && !data ? <Loading /> : (data ?? []).length === 0 ? <div className={ui.card}>Nothing waiting.</div> : (data ?? []).map((a) => (
        <section key={a.id} className={ui.card} aria-label={a.member.name}>
          <div className={s.head}>
            <div>
              <Button appearance="transparent" style={{ padding: 0, minWidth: 0, fontWeight: 600 }} onClick={() => go(`/members/${a.member.id}`)}>{a.member.name}</Button>
              <div className={ui.muted}>{a.member.reference} · {a.member.unit} · asked {new Date(a.asked_at).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' })}</div>
            </div>
            <div className={ui.row}>
              <Button appearance="primary" disabled={busy === a.id} onClick={() => void approve(a)}>Approve</Button>
              <Button disabled={busy === a.id} onClick={() => { setReason(''); setDeclining(a) }}>Decline</Button>
            </div>
          </div>
          <table className={s.table}>
            <thead><tr><th>Detail</th><th>Now</th><th>Asked for</th></tr></thead>
            <tbody>
              {a.changes.map((c) => (
                <tr key={c.field}><td>{labelOf(c.field)}</td><td className={s.from}>{shown(c.field, c.from)}</td><td><strong>{shown(c.field, c.to)}</strong></td></tr>
              ))}
            </tbody>
          </table>
        </section>
      ))}
      {declining && (
        <FormDialog open title={`Decline ${declining.member.name}'s change`} submit="Decline" onClose={() => setDeclining(null)}
          onSubmit={async () => { await post(`/api/member-changes/${declining.id}/decline`, { reason }); setDeclining(null); reload() }}>
          <Field label="Why (the member sees this)" required>
            <Textarea value={reason} onChange={(_, d) => setReason(d.value)} maxLength={255} />
          </Field>
        </FormDialog>
      )}
    </div>
  )
}
