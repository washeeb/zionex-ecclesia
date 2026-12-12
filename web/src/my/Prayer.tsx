import { Badge, Button, Checkbox, Field, Radio, RadioGroup, Textarea, makeStyles, tokens } from '@fluentui/react-components'
import { Loader } from '@washeeb/zionex-office-ui'
import { useCallback, useEffect, useState } from 'react'
import { get, post } from '../api'
import { ZOE } from '../brand'
import { ErrorBar } from '../components/ui'
import { useCard } from './Frame'
import { day } from './money'
import type { MyPrayer } from './types'

const useStyles = makeStyles({
  h: { margin: 0, fontSize: tokens.fontSizeBase400, fontWeight: tokens.fontWeightSemibold },
  muted: { margin: 0, color: tokens.colorNeutralForeground3 },
  text: { margin: 0, whiteSpace: 'pre-line' },
  row: { display: 'flex', gap: tokens.spacingHorizontalS, flexWrap: 'wrap' },
})

const STATUS = { open: ['Open', 'brand'], answered: ['Answered', 'success'], closed: ['Taken back', 'informative'] } as const

function Sent({ p, onChanged }: { p: MyPrayer; onChanged: () => void }) {
  const s = useStyles()
  const card = useCard()
  const [testifying, setTestifying] = useState(false)
  const [testimony, setTestimony] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<unknown>(null)
  const run = async (path: string, body?: object) => {
    setBusy(true)
    setError(null)
    try {
      await post(path, body)
      onChanged()
    } catch (e) {
      setError(e)
    } finally {
      setBusy(false)
    }
  }
  const [label, color] = STATUS[p.status]
  return (
    <section className={card} aria-label={`Prayer request of ${day(p.sent_on)}`}>
      <div className={s.row}>
        <Badge appearance="tint" color={color}>{label}</Badge>
        <span className={s.muted}>{day(p.sent_on)} · {p.sharing === 'pastors' ? 'The pastors only' : p.anonymous ? 'The church, without your name' : 'The church'}</span>
      </div>
      <p className={s.text}>{p.request}</p>
      {p.testimony && <p className={s.text}><strong>Testimony:</strong> {p.testimony}</p>}
      <ErrorBar error={error} />
      {p.status === 'open' && (testifying ? (
        <>
          <Field label="What God has done (optional)">
            <Textarea value={testimony} onChange={(_, d) => setTestimony(d.value)} maxLength={3000} resize="vertical" />
          </Field>
          <div className={s.row}>
            <Button appearance="primary" disabled={busy} onClick={() => void run(`/my-api/prayers/${p.id}/answered`, { testimony: testimony || null })}>Say it was answered</Button>
            <Button disabled={busy} onClick={() => setTestifying(false)}>Cancel</Button>
          </div>
        </>
      ) : (
        <div className={s.row}>
          <Button onClick={() => setTestifying(true)}>It was answered</Button>
          <Button appearance="subtle" disabled={busy} onClick={() => void run(`/my-api/prayers/${p.id}/withdraw`)}>Take it back</Button>
        </div>
      ))}
    </section>
  )
}

/** Prayer requests from the member app (part 11c): sent to the pastors or the church; the member's own list. */
export function PrayerPage() {
  const s = useStyles()
  const card = useCard()
  const [rows, setRows] = useState<MyPrayer[] | null>(null)
  const [request, setRequest] = useState('')
  const [sharing, setSharing] = useState<'pastors' | 'church'>('pastors')
  const [anonymous, setAnonymous] = useState(false)
  const [busy, setBusy] = useState(false)
  const [sent, setSent] = useState(false)
  const [error, setError] = useState<unknown>(null)
  const load = useCallback(() => { get<{ requests: MyPrayer[] }>('/my-api/prayers').then((r) => setRows(r.requests)).catch(setError) }, [])
  useEffect(load, [load])
  const send = async () => {
    setBusy(true)
    setError(null)
    try {
      await post('/my-api/prayers', { request, sharing, anonymous: sharing === 'church' && anonymous })
      setRequest('')
      setSent(true)
      load()
    } catch (e) {
      setError(e)
    } finally {
      setBusy(false)
    }
  }
  return (
    <>
      <section className={card} aria-label="Ask for prayer">
        <h2 className={s.h}>Ask for prayer</h2>
        <form onSubmit={(e) => { e.preventDefault(); void send() }} style={{ display: 'contents' }}>
          <ErrorBar error={error} />
          {sent && <p className={s.muted} role="status">Sent. The pastors have been told.</p>}
          <Field label="Your request" required>
            <Textarea value={request} onChange={(_, d) => { setRequest(d.value); setSent(false) }} maxLength={3000} resize="vertical" rows={4} />
          </Field>
          <Field label="Who may read it">
            <RadioGroup value={sharing} onChange={(_, d) => setSharing(d.value as 'pastors' | 'church')}>
              <Radio value="pastors" label="The pastors only" />
              <Radio value="church" label="The church (it may be read out in a service)" />
            </RadioGroup>
          </Field>
          {sharing === 'church' && <Checkbox checked={anonymous} onChange={(_, d) => setAnonymous(Boolean(d.checked))} label="Leave my name out (the pastors still see it)" />}
          <Button type="submit" appearance="primary" disabled={busy || !request.trim()}>Send</Button>
        </form>
      </section>
      {rows === null ? (!error && <Loader variation={ZOE} />) : rows.length === 0 ? null : (
        <>
          <h2 className={s.h}>What you have asked</h2>
          {rows.map((p) => <Sent key={p.id} p={p} onChanged={load} />)}
        </>
      )}
    </>
  )
}
