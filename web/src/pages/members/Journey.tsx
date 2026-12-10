import { Badge, Button, Field, Input, Table, TableBody, TableCell, TableHeader, TableHeaderCell, TableRow } from '@fluentui/react-components'
import { AddRegular, ArrowDownRegular, ArrowUpRegular } from '@fluentui/react-icons'
import { useCallback, useEffect, useState } from 'react'
import { get, patch, post, put } from '../../api'
import { ErrorBar, FormDialog, Loading, PageHeader, ReasonDialog, useUi } from '../../components/ui'
import { go } from '../../router'
import type { MemberChoices, StageRow } from '../../types'

/**
 * The member journey: Zoe's six starting stages (renamed as the church likes; reports still know them) and the
 * church's own, in order. Managed by someone who looks after members for the whole church.
 */
export function JourneyPage() {
  const ui = useUi()
  const [stages, setStages] = useState<StageRow[] | null>(null)
  const [manage, setManage] = useState(false)
  const [error, setError] = useState<unknown>(null)
  const [dialog, setDialog] = useState<{ kind: 'add' | 'rename' | 'close'; s?: StageRow } | null>(null)
  const [name, setName] = useState('')
  const load = useCallback(() => get<StageRow[]>('/api/journey-stages').then(setStages).catch(setError), [])
  useEffect(() => { void load(); void get<MemberChoices>('/api/members/choices').then((c) => setManage(c.can_manage_stages)).catch(() => {}) }, [load])
  if (!stages) return error ? <ErrorBar error={error} /> : <Loading />
  const act = (fn: () => Promise<StageRow[]>) => { setError(null); void fn().then(setStages).catch(setError) }
  const move = (i: number, by: number) => {
    const ids = stages.map((s) => s.id)
    ;[ids[i], ids[i + by]] = [ids[i + by], ids[i]]
    act(() => put<StageRow[]>('/api/journey-stages/order', { ids }))
  }
  return (
    <div className={ui.page}>
      <PageHeader title="Member journey" intro="The steps people take, from first visit to serving. Rename them in your church's words, and add your own."
        actions={manage && <Button appearance="primary" icon={<AddRegular />} onClick={() => { setName(''); setDialog({ kind: 'add' }) }}>Add a stage</Button>} />
      <ErrorBar error={error} />
      <div className={ui.card}>
        <Table size="small">
          <TableHeader><TableRow><TableHeaderCell>Stage</TableHeaderCell><TableHeaderCell>People now</TableHeaderCell><TableHeaderCell /></TableRow></TableHeader>
          <TableBody>
            {stages.map((s, i) => (
              <TableRow key={s.id}>
                <TableCell><strong>{s.name}</strong> {!s.is_starting && <Badge appearance="tint" size="small">Church's own</Badge>}
                  {!s.is_active && <Badge appearance="outline" color="danger" size="small">Closed</Badge>}</TableCell>
                <TableCell><a href={`/app/members?stage_key=${s.key ?? ''}`} onClick={(e) => { e.preventDefault(); go(`/members?stage_key=${s.key ?? ''}`) }}
                  style={s.key ? undefined : { pointerEvents: 'none' }}>{s.members}</a></TableCell>
                <TableCell>
                  {manage && (
                    <div className={ui.row}>
                      <Button size="small" appearance="subtle" icon={<ArrowUpRegular />} aria-label={`Move ${s.name} up`} disabled={i === 0} onClick={() => move(i, -1)} />
                      <Button size="small" appearance="subtle" icon={<ArrowDownRegular />} aria-label={`Move ${s.name} down`} disabled={i === stages.length - 1} onClick={() => move(i, 1)} />
                      <Button size="small" onClick={() => { setName(s.name); setDialog({ kind: 'rename', s }) }}>Rename</Button>
                      {s.is_active ? <Button size="small" appearance="subtle" onClick={() => setDialog({ kind: 'close', s })}>Close</Button>
                        : <Button size="small" appearance="subtle" onClick={() => act(() => post<StageRow[]>(`/api/journey-stages/${s.id}/reopen`))}>Reopen</Button>}
                    </div>
                  )}
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </div>
      {(dialog?.kind === 'add' || dialog?.kind === 'rename') && (
        <FormDialog open title={dialog.kind === 'add' ? 'Add a stage' : `Rename ${dialog.s!.name}`} submit="Save" onClose={() => setDialog(null)}
          onSubmit={async () => setStages(dialog.kind === 'add' ? await post<StageRow[]>('/api/journey-stages', { name }) : await patch<StageRow[]>(`/api/journey-stages/${dialog.s!.id}`, { name }))}>
          <Field label="Name" required hint={dialog.kind === 'add' ? 'Such as Confirmed, Ordained, or Membership class. It goes last; move it where it belongs.' : undefined}>
            <Input value={name} onChange={(_, d) => setName(d.value)} autoFocus />
          </Field>
        </FormDialog>
      )}
      {dialog?.kind === 'close' && dialog.s && (
        <ReasonDialog open title={`Close ${dialog.s.name}`} submit="Close it" onClose={() => setDialog(null)}
          what="Nobody new can be put at this stage. The people already there stay until they are moved on."
          onSubmit={async (reason) => setStages(await post<StageRow[]>(`/api/journey-stages/${dialog.s!.id}/close`, { reason }))} />
      )}
    </div>
  )
}
