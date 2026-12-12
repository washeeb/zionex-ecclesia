import { Badge, Button, MessageBar, MessageBarBody, MessageBarTitle, Table, TableBody, TableCell, TableHeader, TableHeaderCell, TableRow } from '@fluentui/react-components'
import { useCallback, useEffect, useState } from 'react'
import { get, post } from '../api'
import { ErrorBar, Loading, PageHeader, useUi } from '../components/ui'

type Run = {
  id: string; file_name: string; status: 'running' | 'ok' | 'failed'; started_by: string; started_at: string; finished_at: string | null
  size_bytes: number | null; error: string | null; verified_at: string | null; verify_result: string | null; verify_ok: boolean | null; on_server: boolean
}
export type BackupList = { setup: { passphrase_set: boolean; tools: string | null; folder: string; time: string; keep: number }; runs: Run[] }

const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString('en-GB', { dateStyle: 'medium', timeStyle: 'short' }) : '—')
const size = (b: number | null) => (b == null ? '—' : b < 1048576 ? `${Math.max(1, Math.round(b / 1024))} KB` : `${(b / 1048576).toFixed(1)} MB`)
const STATUS = { running: ['Being made', 'informative'], ok: ['Made', 'success'], failed: ['Failed', 'danger'] } as const

/**
 * Backups (part 12b): the set-up, the list, "Back up now", "Check the newest" (a restore drill into a scratch database)
 * and downloading one. A backup stays encrypted; restoring is done on the server, never from here.
 */
export function BackupsPage() {
  const ui = useUi()
  const [data, setData] = useState<BackupList | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [note, setNote] = useState<string | null>(null)
  const load = useCallback(() => get<BackupList>('/api/backups').then(setData).catch(setError), [])
  useEffect(() => { void load() }, [load])
  // While one is being made or checked, look again every few seconds.
  const busy = !!data?.runs.some((r) => r.status === 'running') || note !== null
  useEffect(() => {
    if (!busy) return
    const t = window.setInterval(() => { void load() }, 4000)
    return () => window.clearInterval(t)
  }, [busy, load])
  useEffect(() => { if (note && data && !data.runs.some((r) => r.status === 'running')) { const t = window.setTimeout(() => setNote(null), 8000); return () => window.clearTimeout(t) } }, [note, data])

  if (!data) return <div className={ui.page}><PageHeader title="Backups" />{error ? <ErrorBar error={error} /> : <Loading />}</div>
  const { setup } = data
  const ready = setup.passphrase_set && !!setup.tools
  const start = async (path: string, said: string) => {
    setError(null)
    try { await post(path, {}); setNote(said); await load() } catch (e) { setError(e) }
  }
  const newest = data.runs.find((r) => r.status === 'ok')

  return (
    <div className={ui.page}>
      <PageHeader title="Backups"
        intro={`A copy of everything (members, giving, accounts, files) is made every night at ${setup.time} and the newest ${setup.keep} stay on the server. Each is encrypted with the backup passphrase.`}
        actions={<>
          <Button appearance="primary" disabled={!ready || busy} onClick={() => void start('/api/backups', 'The backup is being made. This page updates when it is done.')}>Back up now</Button>
          <Button disabled={!ready || !newest || busy} onClick={() => void start('/api/backups/check', 'The newest backup is being checked by restoring it into a scratch database.')}>Check the newest</Button>
        </>} />
      {!setup.passphrase_set && (
        <MessageBar intent="error" layout="multiline"><MessageBarBody><MessageBarTitle>No backup passphrase yet</MessageBarTitle>
          No backup can be made until one is set. On the server, run <code>php artisan zoe:backup:key</code>, write the passphrase down and keep it away from the server: without it no backup can be restored.</MessageBarBody></MessageBar>
      )}
      {!setup.tools && (
        <MessageBar intent="error" layout="multiline"><MessageBarBody><MessageBarTitle>PostgreSQL's backup tools were not found</MessageBarTitle>
          Set <code>BACKUP_PG_BIN</code> in the server's <code>.env</code> to the folder holding pg_dump (on Windows usually <code>C:\Program Files\PostgreSQL\17\bin</code>).</MessageBarBody></MessageBar>
      )}
      {note && <MessageBar intent="info"><MessageBarBody>{note}</MessageBarBody></MessageBar>}
      <ErrorBar error={error} />
      <div className={ui.card}>
        {data.runs.length === 0 ? <p>No backups yet. {ready ? 'The first is made tonight, or now with Back up now.' : ''}</p> : (
          <Table size="small" className={ui.wide}>
            <TableHeader><TableRow>
              <TableHeaderCell style={{ width: 170 }}>When</TableHeaderCell><TableHeaderCell style={{ width: 110 }}>Status</TableHeaderCell>
              <TableHeaderCell style={{ width: 90 }}>Size</TableHeaderCell><TableHeaderCell>Asked for by</TableHeaderCell><TableHeaderCell>Last check</TableHeaderCell><TableHeaderCell style={{ width: 110 }} />
            </TableRow></TableHeader>
            <TableBody>{data.runs.map((r) => (
              <TableRow key={r.id}>
                <TableCell>{when(r.started_at)}</TableCell>
                <TableCell><Badge appearance="tint" color={STATUS[r.status][1]}>{STATUS[r.status][0]}</Badge></TableCell>
                <TableCell>{size(r.size_bytes)}</TableCell>
                <TableCell>{r.started_by}{r.error && <div style={{ whiteSpace: 'normal' }}>{r.error}</div>}</TableCell>
                <TableCell style={{ whiteSpace: 'normal' }}>{r.verified_at ? <><Badge appearance="tint" color={r.verify_ok ? 'success' : 'danger'}>{r.verify_ok ? 'Passed' : 'Problem'}</Badge> {when(r.verified_at)}: {r.verify_result}</> : '—'}</TableCell>
                <TableCell>{r.on_server ? <Button size="small" as="a" href={`/api/backups/${r.id}/download`}>Download</Button> : r.status === 'ok' ? 'No longer on the server' : null}</TableCell>
              </TableRow>
            ))}</TableBody>
          </Table>
        )}
      </div>
      <p>A downloaded backup stays encrypted, so a copy on a USB drive or another computer is safe; keep one away from the building. To put a backup back, see the installation guide (it is done on the server and replaces everything entered since).</p>
    </div>
  )
}
