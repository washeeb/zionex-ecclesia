import { Badge, Button, Input, Select, makeStyles, tokens } from '@fluentui/react-components'
import { Loader } from '@washeeb/zionex-office-ui'
import { useCallback, useEffect, useState } from 'react'
import { get } from '../api'
import { ZOE } from '../brand'
import { ErrorBar } from '../components/ui'
import { useCard } from './Frame'
import { day, when } from './money'
import { go, useQuery } from './nav'
import type { Live, SermonFull, SermonRow, Sermons } from './types'

const useStyles = makeStyles({
  h: { margin: 0, fontSize: tokens.fontSizeBase400, fontWeight: tokens.fontWeightSemibold },
  muted: { margin: 0, color: tokens.colorNeutralForeground3 },
  // 16:9, the width of the card.
  player: { position: 'relative', width: '100%', aspectRatio: '16 / 9', borderRadius: tokens.borderRadiusMedium, overflow: 'hidden', backgroundColor: '#000' },
  frame: { position: 'absolute', inset: 0, width: '100%', height: '100%', border: 'none' },
  list: { margin: 0, padding: 0, listStyle: 'none', display: 'flex', flexDirection: 'column' },
  item: { paddingBlock: tokens.spacingVerticalS, borderBottom: `1px solid ${tokens.colorNeutralStroke2}`, ':last-child': { borderBottom: 'none' } },
  link: { border: 'none', background: 'none', padding: 0, margin: 0, font: 'inherit', color: 'inherit', textAlign: 'left', cursor: 'pointer', display: 'block', width: '100%', ':focus-visible': { outline: `2px solid ${tokens.colorStrokeFocus2}` } },
  find: { display: 'flex', gap: tokens.spacingHorizontalS, flexWrap: 'wrap' },
  text: { margin: 0, whiteSpace: 'pre-line' },
})

function Player({ src, title }: { src: string; title: string }) {
  const s = useStyles()
  return (
    <div className={s.player}>
      <iframe className={s.frame} src={src} title={title} loading="lazy" allowFullScreen referrerPolicy="strict-origin-when-cross-origin"
        allow="accelerometer; autoplay; encrypted-media; gyroscope; picture-in-picture; fullscreen" />
    </div>
  )
}

const line = (x: SermonRow) => [x.speaker, day(x.preached_on), x.scripture, x.series].filter(Boolean).join(' · ')

/** The live service and the sermons in the member app (part 11c). Needs the media extra. */
export function WatchPage() {
  const s = useStyles()
  const card = useCard()
  const [live, setLive] = useState<Live | null>(null)
  const [sermons, setSermons] = useState<Sermons | null>(null)
  const [q, setQ] = useState('')
  const [series, setSeries] = useState('')
  const [page, setPage] = useState(1)
  const [error, setError] = useState<unknown>(null)
  const find = useCallback((p: number) => {
    const qs = new URLSearchParams({ page: String(p), ...(q.trim() ? { q: q.trim() } : {}), ...(series ? { series } : {}) })
    get<Sermons>(`/my-api/sermons?${qs}`).then((r) => { setSermons((old) => p > 1 && old ? { ...r, rows: [...old.rows, ...r.rows] } : r); setPage(p) }).catch(setError)
  }, [q, series])
  useEffect(() => { get<Live>('/my-api/live').then(setLive).catch(setError) }, [])
  // eslint-disable-next-line react-hooks/exhaustive-deps
  useEffect(() => find(1), [series])
  if (!live || !sermons) return error ? <ErrorBar error={error} /> : <Loader variation={ZOE} />
  if (!live.open) return <section className={card}><p style={{ margin: 0 }}>Sermons and live services are not in the app for this church.</p></section>
  return (
    <>
      <ErrorBar error={error} />
      {live.live.map((l) => (
        <section key={l.id} className={card} aria-label={l.title}>
          <div>
            <Badge appearance="filled" color="danger">Live now</Badge>
            <h2 className={s.h} style={{ marginTop: tokens.spacingVerticalXS }}>{l.title}</h2>
            {l.place && <p className={s.muted}>{l.place}</p>}
          </div>
          {l.player ? <Player src={l.player} title={l.title} /> : <p className={s.muted}>The picture is not ready yet.</p>}
          {l.live_cast && live.listen_url && (
            <>
              <p className={s.muted}>Listen only (uses far less data)</p>
              <audio controls preload="none" src={live.listen_url} style={{ width: '100%' }} />
            </>
          )}
        </section>
      ))}
      {live.live.length === 0 && (
        <section className={card} aria-label="Live">
          <h2 className={s.h}>Live</h2>
          <p className={s.muted}>Nothing is live right now.</p>
          {live.next.length > 0 && (
            <ul className={s.list}>
              {live.next.map((l) => <li key={l.id} className={s.item}><strong>{l.title}</strong><br /><span className={s.muted}>{when(l.starts_at)}{l.place ? ` · ${l.place}` : ''}</span></li>)}
            </ul>
          )}
        </section>
      )}
      <section className={card} aria-label="Sermons">
        <h2 className={s.h}>Sermons</h2>
        <form className={s.find} onSubmit={(e) => { e.preventDefault(); find(1) }}>
          <Input value={q} onChange={(_, d) => setQ(d.value)} placeholder="Title, preacher or scripture" aria-label="Find a sermon" style={{ flex: 1, minWidth: '160px' }} />
          {sermons.series.length > 0 && (
            <Select value={series} onChange={(_, d) => setSeries(d.value)} aria-label="Series">
              <option value="">Every series</option>
              {sermons.series.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
            </Select>
          )}
          <Button type="submit">Find</Button>
        </form>
        {sermons.rows.length === 0 ? <p className={s.muted}>No sermons found.</p> : (
          <ul className={s.list}>
            {sermons.rows.map((x) => (
              <li key={x.id} className={s.item}>
                <button type="button" className={s.link} onClick={() => go(`/sermon?id=${x.id}`)}><strong>{x.title}</strong><br /><span className={s.muted}>{line(x)}</span></button>
              </li>
            ))}
          </ul>
        )}
        {sermons.more && <Button onClick={() => find(page + 1)}>Older sermons</Button>}
      </section>
    </>
  )
}

export function SermonPage() {
  const s = useStyles()
  const card = useCard()
  const id = useQuery().get('id') ?? ''
  const [x, setX] = useState<SermonFull | null>(null)
  const [error, setError] = useState<unknown>(null)
  useEffect(() => { get<SermonFull>(`/my-api/sermons/${encodeURIComponent(id)}`).then(setX).catch(setError) }, [id])
  if (!x) return error ? <><ErrorBar error={error} /><Button onClick={() => go('/watch')}>All sermons</Button></> : <Loader variation={ZOE} />
  return (
    <section className={card} aria-label={x.title}>
      <div>
        <h2 className={s.h}>{x.title}</h2>
        <p className={s.muted}>{[line(x), x.place].filter(Boolean).join(' · ')}</p>
      </div>
      {x.player && <Player src={x.player} title={x.title} />}
      {x.video && <video controls preload="metadata" playsInline src={x.video} style={{ width: '100%', borderRadius: tokens.borderRadiusMedium }} />}
      {x.recording_coming && <p className={s.muted}>The recording is on its way.</p>}
      {x.summary && <p className={s.text}>{x.summary}</p>}
      {x.notes && <><h3 className={s.h}>Notes</h3><p className={s.text}>{x.notes}</p></>}
      <Button onClick={() => go('/watch')}>All sermons</Button>
    </section>
  )
}
