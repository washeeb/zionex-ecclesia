import { Badge, Button, Checkbox, Field, Input, MessageBar, MessageBarBody, Radio, RadioGroup, Select, Tab, TabList, Textarea } from '@fluentui/react-components'
import { AddRegular, ArrowLeftRegular, OpenRegular } from '@fluentui/react-icons'
import { Card, DataTable, rememberPage, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useCallback, useEffect, useState } from 'react'
import { get, patch, post, put } from '../../api'
import { ErrorBar, FormDialog, ListBar, Loading, PageHeader, matches, useUi } from '../../components/ui'
import { clearQuery, go, useQuery } from '../../router'
import { day } from '../care/Care'

type Named = { id: string; name: string }
type Series = Named & { description: string | null; is_active: boolean }
export type MediaOptions = {
  places: Named[]; series: Series[]; providers: Record<string, string>; statuses: Record<string, string>
  settings: { public_pages: boolean; cloudflare_code: string | null; intro: string | null; listen_url: string | null; listen_type: 'audio/mpeg' | 'audio/aac' }
  can_wide: boolean; public_url: string; listen_page: string
  stream: StreamSettings
  storage: StorageSettings | null
}
type Where = { files: number; bytes: number }
type StorageSettings = {
  file_storage: 'server' | 'cloud'; ready: boolean; note: string | null; labels: Record<string, string>; plain: string[]
  files: { server: Where; cloud: Where }; keys: Record<string, { set: boolean; value: string | null }>
}
type StreamSettings = {
  provider: 'cloudflare' | 'mux' | 'youtube' | 'own' | null; ready: boolean; own_defaults: Record<string, string>; own_config: string | null; own_auth_url: string; youtube_privacy: 'public' | 'unlisted'; key_labels: Record<string, Record<string, string>>; plain: string[]
  channel: string | null; youtube_connected: boolean; youtube_redirect: string; keys: Record<string, { set: boolean; value: string | null }>
}
type Stream = {
  id: string; title: string; starts_at: string; status: 'scheduled' | 'live' | 'ended' | 'cancelled'; provider: string; unit: Named
  went_live_at: string | null; ended_at: string | null; sermon_id: string | null; link: string | null; playable: boolean
  made_by_zoe: boolean; ingest_url: string | null; provider_note: string | null; live_cast: boolean
}
type SermonRow = {
  id: string; title: string; preached_on: string; speaker: string; scripture: string | null; unit: Named; series: Named | null
  video_provider: string | null; has_video: boolean; is_published: boolean
}
type SermonFull = SermonRow & { summary: string | null; notes: string | null; speaker_member_id: string | null; video: string | null; embed: string | null; public_url: string | null
  file_url: string | null; recording_note: string | null }
const OWN = "The church's own media server"
const providerName = (o: MediaOptions | null | undefined, p: string) => (p === 'own' ? OWN : o?.providers[p] ?? p)

const today = () => new Date().toISOString().slice(0, 10)
const when = (iso: string) => new Date(iso).toLocaleString(undefined, { weekday: 'short', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' })
/** An ISO time as the value a datetime-local box takes (local time, to the minute). */
const local = (iso: string) => { const d = new Date(iso); d.setMinutes(d.getMinutes() - d.getTimezoneOffset()); return d.toISOString().slice(0, 16) }
const STATUS_COLOUR = { scheduled: 'informative', live: 'danger', ended: 'subtle', cancelled: 'subtle' } as const

function useMediaOptions(tick = 0) {
  return useLoad(() => get<MediaOptions>('/api/media/options'), [tick])
}

/** The church's public pages: open or shut, a line at the top, the Cloudflare address. */
function SettingsDialog({ o, onClose, onSaved }: { o: MediaOptions; onClose: () => void; onSaved: () => void }) {
  const ui = useUi()
  const [open, setOpen] = useState(o.settings.public_pages)
  const [intro, setIntro] = useState(o.settings.intro ?? '')
  const [code, setCode] = useState(o.settings.cloudflare_code ?? '')
  const [listen, setListen] = useState(o.settings.listen_url ?? '')
  const [listenType, setListenType] = useState(o.settings.listen_type)
  return (
    <FormDialog open title="Public watch and sermon pages" submit="Save" onClose={onClose}
      onSubmit={async () => { await put('/api/media/settings', { public_pages: open, intro: intro || null, cloudflare_code: code || null, listen_url: listen || null, listen_type: listenType }); onSaved() }}>
      <p className={ui.muted} style={{ marginTop: 0 }}>Anyone with the address can watch live services and read published sermons, without signing in. Put the address on the church's website and social pages.</p>
      <Checkbox checked={open} onChange={(_, x) => setOpen(x.checked === true)} label="Open the pages" />
      <p style={{ margin: 0 }}><a href={o.public_url} target="_blank" rel="noreferrer">{o.public_url}</a></p>
      <Field label="A line at the top" hint="Such as: Join us every Sunday at 9 am."><Input value={intro} onChange={(_, x) => setIntro(x.value)} maxLength={500} /></Field>
      <Field label="Cloudflare Stream address" hint="Only if you stream with Cloudflare: the customer-… part of the address it gave you. It is filled in from the first Cloudflare link pasted.">
        <Input value={code} onChange={(_, x) => setCode(x.value)} maxLength={120} placeholder="customer-abc123" /></Field>
      <Field label="Live audio address (live cast)" hint={`Optional: the church's live audio from Icecast, Shoutcast or a radio host, starting with https://. Live services marked as a live cast play it on ${o.listen_page} and in podcast apps that show live episodes. Listening takes far less data than watching.`}>
        <Input value={listen} onChange={(_, x) => setListen(x.value)} maxLength={500} placeholder="https://radio.example.org/live" /></Field>
      {listen && <Field label="The live audio is">
        <RadioGroup layout="horizontal" value={listenType} onChange={(_, x) => setListenType(x.value as 'audio/mpeg' | 'audio/aac')}>
          <Radio value="audio/mpeg" label="MP3" /><Radio value="audio/aac" label="AAC" />
        </RadioGroup></Field>}
    </FormDialog>
  )
}

const PROVIDER_HELP: Record<string, string> = {
  cloudflare: 'In Cloudflare: the Account ID is on the Stream page; make an API token with the Stream: Edit permission.',
  mux: 'In Mux: Settings › Access tokens › Generate new token, with Mux Video read and write.',
  own: 'MediaMTX on the church\'s server: the streaming software sends to it, viewers watch its player, and Zoe decides who may do either and keeps each recording. Its player address must be https (put port 8888 behind the web server). Save, then paste the lines shown into mediamtx.yml and restart it.',
  youtube: 'In Google Cloud: turn on the YouTube Data API v3, make an OAuth client of the Web application kind, and add the address below as an authorised redirect address. Then save, and press Connect the channel.',
}

const size = (n: number) => (n < 1024 * 1024 * 1024 ? `${Math.max(n ? 1 : 0, Math.round(n / 1024 / 1024))} MB` : `${(n / 1024 / 1024 / 1024).toFixed(1)} GB`)
const files = (w: Where) => `${w.files} ${w.files === 1 ? 'file' : 'files'} (${size(w.bytes)})`
const CLOUD_HINT: Record<string, string> = {
  endpoint: 'Cloudflare R2: https://<account id>.r2.cloudflarestorage.com · Backblaze B2: https://s3.<region>.backblazeb2.com · Wasabi: https://s3.<region>.wasabisys.com',
  region: 'auto for Cloudflare R2; otherwise as the service shows it, such as eu-west-1 or us-east-005.',
  key: 'Make a key that may read and write only this bucket.',
}

/** Where podcast audio and recordings go: this server, or the church's own cloud storage. Secrets are never shown back. */
function FileStorageDialog({ s, onClose, onSaved }: { s: StorageSettings; onClose: () => void; onSaved: () => void }) {
  const ui = useUi()
  const [where, setWhere] = useState(s.file_storage)
  const [keys, setKeys] = useState<Record<string, string>>(() => Object.fromEntries(Object.entries(s.keys).map(([k, v]) => [k, v.value ?? ''])))
  const [said, setSaid] = useState<string | null>(null)
  const [failed, setFailed] = useState<unknown>(null)
  const save = () => put('/api/media/file-storage', { file_storage: where, keys })
  const away = s.file_storage === 'cloud' ? s.files.server : s.files.cloud
  const moving = !!s.note?.startsWith('Moving files')
  return (
    <FormDialog open title="Where podcast audio and recordings are kept" submit="Save" onClose={onClose} onSubmit={async () => { await save(); onSaved() }}>
      <p className={ui.muted} style={{ marginTop: 0 }}>Kept on this server, they use its disk, and every listener and viewer downloads them through its internet
        connection. Kept in the church's own cloud storage (Amazon S3, Cloudflare R2, Backblaze B2, Wasabi and the like), they are fetched from there.
        Zoe's addresses, the podcast feed's included, stay the same either way.</p>
      <ErrorBar error={failed} />
      {said && <MessageBar intent="success"><MessageBarBody>{said}</MessageBarBody></MessageBar>}
      {s.note && <MessageBar intent={s.note.startsWith('Stopped') ? 'warning' : 'info'}><MessageBarBody>{s.note}</MessageBarBody></MessageBar>}
      <p style={{ margin: 0 }}>On this server: {files(s.files.server)}. In the cloud storage: {files(s.files.cloud)}.</p>
      <Field label="Keep new files">
        <RadioGroup value={where} onChange={(_, x) => { setWhere(x.value as 'server' | 'cloud'); setSaid(null) }}>
          <Radio value="server" label="On this server" /><Radio value="cloud" label="In the church's cloud storage" />
        </RadioGroup>
      </Field>
      {(where === 'cloud' || s.ready) && Object.entries(s.labels).map(([k, label]) => {
        const saved = s.keys[k]?.set && s.keys[k]?.value === null
        return <Field key={k} label={label} hint={saved ? 'Saved. Leave empty to keep it.' : CLOUD_HINT[k]}>
          <Input type={s.plain.includes(k) ? 'text' : 'password'} value={keys[k] ?? ''} onChange={(_, x) => setKeys({ ...keys, [k]: x.value })}
            autoComplete="off" maxLength={500} placeholder={saved ? '••••••••' : undefined} />
        </Field>
      })}
      <div className={ui.row}>
        {(where === 'cloud' || s.ready) && <Button appearance="subtle" onClick={async () => {
          setFailed(null); setSaid(null)
          try { await save(); onSaved(); setSaid((await post<{ message: string }>('/api/media/file-storage/check', {})).message) } catch (e) { setFailed(e) }
        }}>Save and check</Button>}
        {away.files > 0 && !moving && where === s.file_storage && <Button onClick={async () => {
          setFailed(null); setSaid(null)
          try { await post('/api/media/file-storage/move', {}); onSaved() } catch (e) { setFailed(e) }
        }}>Move {files(away)} {s.file_storage === 'cloud' ? 'to the cloud storage' : 'back to this server'}</Button>}
        {moving && <Button appearance="subtle" onClick={onSaved}>Look again</Button>}
      </div>
    </FormDialog>
  )
}

/** The provider Zoe sets live streams up with, and its keys (never shown back: an empty box keeps the saved key). */
function StreamProviderDialog({ o, onClose, onSaved }: { o: MediaOptions; onClose: () => void; onSaved: () => void }) {
  const ui = useUi()
  const s = o.stream
  const [provider, setProvider] = useState<string>(s.provider ?? '')
  const [keys, setKeys] = useState<Record<string, string>>(() => Object.fromEntries(Object.entries(s.keys).map(([k, v]) => [k, v.value ?? ''])))
  const [copied, setCopied] = useState(false)
  const [privacy, setPrivacy] = useState(s.youtube_privacy)
  const [said, setSaid] = useState<string | null>(null)
  const [failed, setFailed] = useState<unknown>(null)
  const same = provider === (s.provider ?? '')
  const save = () => put('/api/media/stream-settings', { stream_provider: provider || null, keys, youtube_privacy: privacy })
  return (
    <FormDialog open title="Stream provider" submit="Save" onClose={onClose} onSubmit={async () => { await save(); onSaved() }}>
      <p className={ui.muted} style={{ marginTop: 0 }}>With a provider set up here, Zoe creates each live service's stream itself and gives the address and key
        for the streaming software (such as OBS). Without one, set the stream up at the provider and paste its link.</p>
      <ErrorBar error={failed} />
      {said && <MessageBar intent="success"><MessageBarBody>{said}</MessageBarBody></MessageBar>}
      <Field label="Provider">
        <Select value={provider} onChange={(_, x) => { setProvider(x.value); setKeys(x.value === 'own' ? { ...s.own_defaults } : {}); setSaid(null) }}>
          <option value="">None: paste links</option><option value="cloudflare">Cloudflare Stream</option><option value="mux">Mux</option><option value="youtube">YouTube</option>
          <option value="own">{OWN} (MediaMTX)</option>
        </Select>
      </Field>
      {provider && <p className={ui.muted} style={{ margin: 0 }}>{PROVIDER_HELP[provider]}</p>}
      {provider === 'youtube' && <Field label="Redirect address for Google"><Input readOnly value={s.youtube_redirect} /></Field>}
      {provider && Object.entries(s.key_labels[provider] ?? {}).map(([k, label]) => {
        const saved = same && s.keys[k]?.set
        return <Field key={k} label={label} hint={saved && s.keys[k]?.value === null ? 'Saved. Leave empty to keep it.' : undefined}>
          <Input type={s.plain.includes(k) ? 'text' : 'password'} value={keys[k] ?? ''} onChange={(_, x) => setKeys({ ...keys, [k]: x.value })}
            autoComplete="off" maxLength={500} placeholder={saved && s.keys[k]?.value === null ? '••••••••' : undefined} />
        </Field>
      })}
      {provider === 'youtube' && <Field label="Who can find the broadcasts on YouTube">
        <RadioGroup value={privacy} onChange={(_, x) => setPrivacy(x.value as 'public' | 'unlisted')}>
          <Radio value="public" label="Anyone (public)" /><Radio value="unlisted" label="Only people with the link, or the church's watch page (unlisted)" />
        </RadioGroup>
      </Field>}
      {provider === 'youtube' && same && <p style={{ margin: 0 }}>{s.youtube_connected ? `Connected${s.channel ? ` to ${s.channel}` : ''}.` : 'The channel is not connected yet.'}</p>}
      {provider === 'own' && same && s.own_config && <Field label="For mediamtx.yml" hint="Paste these lines into the media server's mediamtx.yml (replacing the same settings there), then restart it.">
        <Textarea readOnly value={s.own_config} rows={9} textarea={{ style: { fontFamily: 'Consolas, monospace', fontSize: 12 } }} />
        <div><Button size="small" onClick={() => { void navigator.clipboard?.writeText(s.own_config ?? ''); setCopied(true) }}>{copied ? 'Copied' : 'Copy the lines'}</Button></div>
      </Field>}
      {provider && <div className={ui.row}>
        {provider === 'youtube' && <Button onClick={async () => {
          setFailed(null)
          try { await save(); const r = await post<{ url: string }>('/api/media/youtube/connect', {}); window.location.assign(r.url) } catch (e) { setFailed(e) }
        }}>{s.youtube_connected && same ? 'Connect again' : 'Connect the channel'}</Button>}
        <Button appearance="subtle" onClick={async () => {
          setFailed(null); setSaid(null)
          try { await save(); onSaved(); setSaid((await post<{ message: string }>('/api/media/stream-settings/check', {})).message) } catch (e) { setFailed(e) }
        }}>Save and check the keys</Button>
      </div>}
    </FormDialog>
  )
}

/** Where the streaming software sends the video, and the key. */
function KeyDialog({ stream, onClose }: { stream: Stream; onClose: () => void }) {
  const ui = useUi()
  const { data, error } = useLoad(() => get<{ ingest_url: string; stream_key: string }>(`/api/live/${stream.id}/key`), [stream.id])
  const [shown, setShown] = useState(false)
  return (
    <FormDialog open title={`Streaming software settings: ${stream.title}`} submit="Close" cancel={false} onClose={onClose} onSubmit={async () => onClose()}>
      <ErrorBar error={error} />
      <p className={ui.muted} style={{ marginTop: 0 }}>In OBS: Settings › Stream › Service: Custom. Keep the key to yourself: anyone with it can stream to the church's page.</p>
      {data && <>
        <Field label="Server"><Input readOnly value={data.ingest_url} /></Field>
        <Field label="Stream key"><Input readOnly type={shown ? 'text' : 'password'} value={data.stream_key} /></Field>
        <div className={ui.row}>
          <Button size="small" onClick={() => setShown(!shown)}>{shown ? 'Hide the key' : 'Show the key'}</Button>
          <Button size="small" onClick={() => void navigator.clipboard?.writeText(data.ingest_url)}>Copy the server</Button>
          <Button size="small" onClick={() => void navigator.clipboard?.writeText(data.stream_key)}>Copy the key</Button>
        </div>
      </>}
    </FormDialog>
  )
}

function VideoFields({ o, provider, video, onProvider, onVideo, required }: {
  o: MediaOptions; provider: string; video: string; onProvider: (v: string) => void; onVideo: (v: string) => void; required?: boolean
}) {
  return (
    <div style={{ display: 'grid', gap: 8 }}>
      <Field label="Streams from" required={required}>
        <Select value={provider} onChange={(_, x) => onProvider(x.value)}>
          {!required && <option value="">No recording</option>}
          {Object.entries(o.providers).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
        </Select>
      </Field>
      {provider && <Field label="Link" required hint={provider === 'youtube' ? 'The YouTube link, such as https://youtu.be/… or https://www.youtube.com/live/…'
        : provider === 'cloudflare' ? 'The Cloudflare Stream link, or the video id.' : 'The Mux playback link, or the playback id.'}>
        <Input value={video} onChange={(_, x) => onVideo(x.value)} maxLength={500} /></Field>}
    </div>
  )
}

/** Schedule a live service, or change one still to come. */
function StreamDialog({ o, stream, canMake, onClose, onSaved }: { o: MediaOptions; stream?: Stream; canMake: boolean; onClose: () => void; onSaved: () => void }) {
  const ui = useUi()
  const [d, setD] = useState({ unit_id: stream?.unit.id ?? o.places[0]?.id ?? '', title: stream?.title ?? 'Sunday service',
    starts_at: stream ? local(stream.starts_at) : '', provider: stream?.provider ?? 'youtube', source: stream?.link ?? '' })
  const [make, setMake] = useState(!stream && canMake)
  const [cast, setCast] = useState(stream?.live_cast ?? !!o.settings.listen_url)
  const madeOn = o.stream.provider === 'own' ? "the church's own media server" : o.stream.provider ? providerName(o, o.stream.provider) : ''
  return (
    <FormDialog open title={stream ? `Change ${stream.title}` : 'Schedule a live service'} submit={stream ? 'Save' : 'Schedule it'} onClose={onClose}
      onSubmit={async () => {
        if (!d.starts_at) throw new Error('Say when it starts.')
        const live_cast = !!o.settings.listen_url && cast
        const body = stream?.made_by_zoe ? { unit_id: d.unit_id, title: d.title, starts_at: new Date(d.starts_at).toISOString(), live_cast }
          : make ? { unit_id: d.unit_id, title: d.title, starts_at: new Date(d.starts_at).toISOString(), make: true, live_cast }
          : { ...d, starts_at: new Date(d.starts_at).toISOString(), live_cast }
        if (stream) await patch(`/api/live/${stream.id}`, body)
        else await post('/api/live', body)
        onSaved()
      }}>
      {!stream && canMake && <RadioGroup value={make ? 'make' : 'paste'} onChange={(_, x) => setMake(x.value === 'make')}>
        <Radio value="make" label={`Zoe sets the stream up on ${madeOn}`} />
        <Radio value="paste" label="I set it up myself: paste its link" />
      </RadioGroup>}
      {!make && !stream?.made_by_zoe && <p className={ui.muted} style={{ marginTop: 0 }}>Set up the live stream with YouTube, Cloudflare Stream or Mux first, then paste its link here. It plays in the church's own watch page.</p>}
      {make && <p className={ui.muted} style={{ marginTop: 0 }}>Once it is scheduled, open its streaming software settings for the server and key.</p>}
      <Field label="At" required>
        <Select value={d.unit_id} onChange={(_, x) => setD({ ...d, unit_id: x.value })}>{o.places.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</Select>
      </Field>
      <Field label="Title" required><Input value={d.title} onChange={(_, x) => setD({ ...d, title: x.value })} maxLength={200} /></Field>
      <Field label="Starts" required><Input type="datetime-local" value={d.starts_at} onChange={(_, x) => setD({ ...d, starts_at: x.value })} /></Field>
      {!make && !stream?.made_by_zoe && <VideoFields o={o} required provider={d.provider} video={d.source} onProvider={(v) => setD({ ...d, provider: v })} onVideo={(v) => setD({ ...d, source: v })} />}
      {o.settings.listen_url && <Checkbox checked={cast} onChange={(_, x) => setCast(x.checked === true)}
        label="Also a live cast: the live audio on the listen page and in podcast apps" />}
    </FormDialog>
  )
}

/** Keep an ended live service as a sermon. */
function KeepDialog({ o, stream, onClose, onSaved }: { o: MediaOptions; stream: Stream; onClose: () => void; onSaved: (id: string) => void }) {
  const ui = useUi()
  const [d, setD] = useState({ title: stream.title, speaker: '', scripture: '', series_id: '', video: '', is_published: true })
  return (
    <FormDialog open title="Keep it as a sermon" submit="Keep it" onClose={onClose}
      onSubmit={async () => {
        const r = await post<{ id: string }>(`/api/live/${stream.id}/keep`, { ...d, series_id: d.series_id || null, video: d.video || null, scripture: d.scripture || null })
        onSaved(r.id)
      }}>
      <Field label="Title" required><Input value={d.title} onChange={(_, x) => setD({ ...d, title: x.value })} maxLength={200} /></Field>
      <Field label="Preached by" required><Input value={d.speaker} onChange={(_, x) => setD({ ...d, speaker: x.value })} maxLength={120} /></Field>
      <Field label="Scripture"><Input value={d.scripture} onChange={(_, x) => setD({ ...d, scripture: x.value })} maxLength={200} placeholder="John 3:16-21" /></Field>
      <Field label="Series"><Select value={d.series_id} onChange={(_, x) => setD({ ...d, series_id: x.value })}>
        <option value="">None</option>{o.series.filter((s) => s.is_active).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</Select></Field>
      {stream.provider === 'own' && <p className={ui.muted} style={{ margin: 0 }}>Zoe fetches the recording from the media server and keeps it, which can take a few minutes.</p>}
      {stream.provider !== 'youtube' && stream.provider !== 'own' && <Field label="Recording link" hint="Cloudflare and Mux keep the recording under its own id: paste it here. Leave empty to use the live link.">
        <Input value={d.video} onChange={(_, x) => setD({ ...d, video: x.value })} maxLength={500} /></Field>}
      <Checkbox checked={d.is_published} onChange={(_, x) => setD({ ...d, is_published: x.checked === true })} label="Show it on the public sermon page" />
      <p className={ui.muted} style={{ margin: 0 }}>Notes and a summary can be added on the sermon afterwards.</p>
    </FormDialog>
  )
}

/** Live services: coming up and past. */
export function LivePage() {
  const ui = useUi()
  const query = useQuery()
  const [tab, setTab] = useState<'coming' | 'past'>('coming')
  const [tick, setTick] = useState(0)
  const refresh = useCallback(() => setTick((x) => x + 1), [])
  const [dialog, setDialog] = useState<null | 'new' | 'settings' | 'provider' | 'storage' | { edit: Stream } | { keep: Stream } | { key: Stream }>(null)
  const [failed, setFailed] = useState<unknown>(null)
  const [youtube, setYoutube] = useState<{ ok: boolean; text: string } | null>(null)
  useEffect(() => {
    if (query.get('new')) { setDialog('new'); clearQuery() }
    const ok = query.get('youtube_ok'), bad = query.get('youtube_error')
    if (ok || bad) { setYoutube({ ok: !!ok, text: (ok ?? bad) as string }); clearQuery() }
  }, [query])
  const { data: o, error: oError } = useMediaOptions(tick)
  const { data, loading, error } = useLoad(() => get<{ rows: Stream[]; can_make: boolean }>(`/api/live?status=${tab}`), [tab, tick])
  const act = async (s: Stream, to: 'live' | 'ended' | 'cancelled') => {
    setFailed(null)
    try { await post(`/api/live/${s.id}/${to}`); refresh() } catch (e) { setFailed(e) }
  }
  const columns: Column<Stream>[] = [
    { key: 'title', label: 'Live service', render: (s) => <>{s.title}{s.link && <> <a href={s.link} target="_blank" rel="noreferrer" aria-label={`Open ${s.title} at the provider`}><OpenRegular /></a></>}
      <div className={ui.muted}>{providerName(o, s.provider)}{s.made_by_zoe && ' · set up by Zoe'}{s.live_cast && ' · live cast'}
        {!s.playable && (s.provider === 'own' ? ' · set the media server\'s player address' : ' · add the Cloudflare address in the public pages settings')}</div>
      {s.provider_note && <div style={{ color: 'var(--colorPaletteRedForeground1)', fontSize: 12 }}>{s.provider_note}</div>}</> },
    { key: 'when', label: 'Starts', render: (s) => when(s.starts_at) },
    { key: 'place', label: 'Place', render: (s) => s.unit.name },
    { key: 'status', label: 'Now', render: (s) => <Badge appearance={s.status === 'live' ? 'filled' : 'tint'} color={STATUS_COLOUR[s.status]}>{o?.statuses[s.status] ?? s.status}</Badge> },
    { key: 'act', label: '', render: (s) => <div className={ui.row}>
      {s.status === 'scheduled' && <Button size="small" appearance="primary" onClick={() => void act(s, 'live')}>Go live</Button>}
      {s.status === 'live' && <Button size="small" appearance="primary" onClick={() => void act(s, 'ended')}>End</Button>}
      {s.made_by_zoe && (s.status === 'scheduled' || s.status === 'live') && <Button size="small" onClick={() => setDialog({ key: s })}>Server and key</Button>}
      {s.status === 'scheduled' && <Button size="small" appearance="subtle" onClick={() => setDialog({ edit: s })}>Change</Button>}
      {s.status === 'scheduled' && <Button size="small" appearance="subtle" onClick={() => void act(s, 'cancelled')}>Call off</Button>}
      {s.status === 'ended' && !s.sermon_id && <Button size="small" onClick={() => setDialog({ keep: s })}>Keep as a sermon…</Button>}
      {s.sermon_id && <Button size="small" appearance="subtle" onClick={() => go(`/sermons/${s.sermon_id}`)}>The sermon</Button>}
    </div> },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Live services" intro="Services streamed live, shown in the church's own watch page. Go live when the stream starts, and end it afterwards."
        actions={o && <div className={ui.row}>
          <Button appearance="primary" icon={<AddRegular />} onClick={() => setDialog('new')}>Schedule a live service</Button>
          {o.can_wide && <Button onClick={() => setDialog('settings')}>Public pages…</Button>}
          {o.can_wide && <Button onClick={() => setDialog('provider')}>Stream provider…</Button>}
          {o.storage && <Button onClick={() => setDialog('storage')}>File storage…</Button>}
        </div>} />
      <ErrorBar error={oError ?? error ?? failed} />
      {youtube && <MessageBar intent={youtube.ok ? 'success' : 'error'}><MessageBarBody>{youtube.text}</MessageBarBody></MessageBar>}
      {o && <p className={ui.muted} style={{ margin: 0 }}>{o.settings.public_pages
        ? <>The watch page is open: <a href={o.public_url} target="_blank" rel="noreferrer">{o.public_url}</a></>
        : 'The public watch page is shut.'}</p>}
      <TabList selectedValue={tab} onTabSelect={(_, d) => setTab(d.value as 'coming' | 'past')}>
        <Tab value="coming">Coming up and live</Tab><Tab value="past">Past</Tab>
      </TabList>
      <div className={ui.card}>
        <DataTable label="Live services" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={640}
          empty={tab === 'coming' ? 'Nothing scheduled.' : 'No past live services.'} />
      </div>
      {o && dialog === 'new' && <StreamDialog o={o} canMake={!!data?.can_make} onClose={() => setDialog(null)} onSaved={refresh} />}
      {o && dialog === 'provider' && <StreamProviderDialog o={o} onClose={() => setDialog(null)} onSaved={refresh} />}
      {o?.storage && dialog === 'storage' && <FileStorageDialog s={o.storage} onClose={() => setDialog(null)} onSaved={refresh} />}
      {dialog && typeof dialog === 'object' && 'key' in dialog && <KeyDialog stream={dialog.key} onClose={() => setDialog(null)} />}
      {o && dialog === 'settings' && <SettingsDialog o={o} onClose={() => setDialog(null)} onSaved={refresh} />}
      {o && dialog && typeof dialog === 'object' && 'edit' in dialog && <StreamDialog o={o} stream={dialog.edit} canMake={false} onClose={() => setDialog(null)} onSaved={refresh} />}
      {o && dialog && typeof dialog === 'object' && 'keep' in dialog && <KeepDialog o={o} stream={dialog.keep} onClose={() => setDialog(null)} onSaved={(id) => go(`/sermons/${id}`)} />}
    </div>
  )
}

/** Add a sermon, or change one (when `sermon` is given). */
function SermonDialog({ o, sermon, onClose, onSaved }: { o: MediaOptions; sermon?: SermonFull; onClose: () => void; onSaved: (id: string) => void }) {
  const [d, setD] = useState({ unit_id: sermon?.unit.id ?? o.places[0]?.id ?? '', title: sermon?.title ?? '', preached_on: sermon?.preached_on ?? today(),
    speaker: sermon?.speaker ?? '', scripture: sermon?.scripture ?? '', series_id: sermon?.series?.id ?? '', summary: sermon?.summary ?? '', notes: sermon?.notes ?? '',
    video_provider: sermon?.video_provider ?? '', video: sermon?.video ?? '', is_published: sermon?.is_published ?? false })
  const set = (k: keyof typeof d) => (_: unknown, x: { value: string }) => setD({ ...d, [k]: x.value })
  return (
    <FormDialog open title={sermon ? `Change ${sermon.title}` : 'Add a sermon'} submit={sermon ? 'Save' : 'Add it'} onClose={onClose}
      onSubmit={async () => {
        const body = { ...d, series_id: d.series_id || null, scripture: d.scripture || null, summary: d.summary || null, notes: d.notes || null,
          video_provider: d.video_provider || null, video: d.video_provider && d.video_provider !== 'own' ? d.video : null }
        if (sermon) { await patch(`/api/sermons/${sermon.id}`, body); onSaved(sermon.id); return }
        const r = await post<{ id: string }>('/api/sermons', body)
        onSaved(r.id)
      }}>
      <Field label="Title" required><Input value={d.title} onChange={set('title')} maxLength={200} /></Field>
      <Field label="Preached by" required><Input value={d.speaker} onChange={set('speaker')} maxLength={120} /></Field>
      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
        <Field label="At" required style={{ flex: '1 1 12rem' }}>
          <Select value={d.unit_id} onChange={set('unit_id')}>{o.places.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</Select></Field>
        <Field label="On" required><Input type="date" value={d.preached_on} max={today()} onChange={set('preached_on')} /></Field>
      </div>
      <Field label="Scripture"><Input value={d.scripture} onChange={set('scripture')} maxLength={200} placeholder="John 3:16-21" /></Field>
      <Field label="Series"><Select value={d.series_id} onChange={set('series_id')}>
        <option value="">None</option>{o.series.filter((s) => s.is_active || s.id === d.series_id).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</Select></Field>
      <Field label="Summary" hint="A few lines, shown under the video."><Textarea value={d.summary} onChange={set('summary')} maxLength={1000} /></Field>
      <Field label="Notes" hint="Sermon notes or an outline, for people to follow or read later."><Textarea value={d.notes} onChange={set('notes')} rows={6} /></Field>
      {d.video_provider === 'own'
        ? <p style={{ margin: 0 }}>The recording is kept from the church's own media server.</p>
        : <VideoFields o={o} provider={d.video_provider} video={d.video} onProvider={(v) => setD({ ...d, video_provider: v })} onVideo={(v) => setD({ ...d, video: v })} />}
      <Checkbox checked={d.is_published} onChange={(_, x) => setD({ ...d, is_published: x.checked === true })} label="Show it on the public sermon page" />
    </FormDialog>
  )
}

/** Add a series, or change one. */
function SeriesDialog({ series, onClose, onSaved }: { series?: Series; onClose: () => void; onSaved: () => void }) {
  const [d, setD] = useState({ name: series?.name ?? '', description: series?.description ?? '', is_active: series?.is_active ?? true })
  return (
    <FormDialog open title={series ? `Change ${series.name}` : 'Add a series'} submit={series ? 'Save' : 'Add it'} onClose={onClose}
      onSubmit={async () => {
        if (series) await patch(`/api/sermon-series/${series.id}`, { ...d, description: d.description || null })
        else await post('/api/sermon-series', { name: d.name, description: d.description || null })
        onSaved()
      }}>
      <Field label="Name" required><Input value={d.name} onChange={(_, x) => setD({ ...d, name: x.value })} maxLength={150} /></Field>
      <Field label="About it"><Textarea value={d.description} onChange={(_, x) => setD({ ...d, description: x.value })} maxLength={1000} /></Field>
      {series && <Checkbox checked={d.is_active} onChange={(_, x) => setD({ ...d, is_active: x.checked === true })} label="Still offered for new sermons" />}
    </FormDialog>
  )
}

/** The sermon archive. */
export function SermonsPage() {
  const ui = useUi()
  const query = useQuery()
  const [tick, setTick] = useState(0)
  const refresh = useCallback(() => setTick((x) => x + 1), [])
  const [q, setQ] = useState('')
  const [series, setSeries] = useState('')
  const [dialog, setDialog] = useState<null | 'new' | 'series' | { series: Series }>(null)
  useEffect(() => { if (query.get('new')) { setDialog('new'); clearQuery() } }, [query])
  const { data: o, error: oError } = useMediaOptions(tick)
  const { data, loading, error } = useLoad(() => get<{ rows: SermonRow[]; total: number }>(`/api/sermons?all=1${series ? `&series_id=${series}` : ''}`), [series, tick])
  const rows = (data?.rows ?? []).filter((s) => matches(q, s.title, s.speaker, s.scripture, s.series?.name, s.unit.name))
  const columns: Column<SermonRow>[] = [
    { key: 'title', label: 'Sermon', render: (s) => <>
      <a href={`/app/sermons/${s.id}`} onClick={(e) => { e.preventDefault(); go(`/sermons/${s.id}`) }}>{s.title}</a>
      {s.scripture && <div style={{ fontSize: 12 }}>{s.scripture}</div>}</> },
    { key: 'on', label: 'Preached', render: (s) => <>{day(s.preached_on)}<div style={{ fontSize: 12 }}>{s.speaker}</div></> },
    { key: 'series', label: 'Series', render: (s) => s.series?.name ?? '' },
    { key: 'place', label: 'Place', render: (s) => s.unit.name },
    { key: 'state', label: '', render: (s) => <>{s.is_published ? <Badge appearance="tint" color="success">Public</Badge> : <Badge appearance="tint" color="subtle">Not public</Badge>}
      {!s.has_video && <> <Badge appearance="tint" color="warning">No recording</Badge></>}</> },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Sermons" intro="Every sermon: who preached it, the scripture, notes and the recording. Those marked public show on the church's sermon page."
        actions={o && <div className={ui.row}>
          <Button appearance="primary" icon={<AddRegular />} onClick={() => setDialog('new')}>Add a sermon</Button>
          <Button onClick={() => setDialog('series')}>Add a series</Button>
        </div>} />
      <ErrorBar error={oError ?? error} />
      {o && o.series.length > 0 && <div className={ui.row}>
        <Field label="Series"><Select value={series} onChange={(_, x) => setSeries(x.value)}>
          <option value="">Every series</option>{o.series.map((s) => <option key={s.id} value={s.id}>{s.name}{s.is_active ? '' : ' (closed)'}</option>)}</Select></Field>
        {series && <Button appearance="subtle" onClick={() => { const s = o.series.find((x) => x.id === series); if (s) setDialog({ series: s }) }}>Change this series</Button>}
      </div>}
      <ListBar q={q} onQ={setQ} label="Find a sermon, preacher or scripture" name="sermons" total={rows.length} />
      <div className={ui.card}>
        <DataTable label="Sermons" columns={columns} rows={rows} loading={loading} minWidth={620} empty={q ? 'No sermon matches.' : 'No sermons yet.'} />
      </div>
      {o && dialog === 'new' && <SermonDialog o={o} onClose={() => setDialog(null)} onSaved={(id) => go(`/sermons/${id}`)} />}
      {dialog === 'series' && <SeriesDialog onClose={() => setDialog(null)} onSaved={refresh} />}
      {dialog && typeof dialog === 'object' && <SeriesDialog series={dialog.series} onClose={() => setDialog(null)} onSaved={refresh} />}
    </div>
  )
}

/** One sermon: the recording, the scripture and the notes. */
export function SermonDetail({ id }: { id: string }) {
  const ui = useUi()
  const [tick, setTick] = useState(0)
  const { data: s, error } = useLoad(() => get<SermonFull>(`/api/sermons/${id}`), [id, tick])
  const { data: o } = useMediaOptions()
  const [editing, setEditing] = useState(false)
  const [fetchFailed, setFetchFailed] = useState<unknown>(null)
  useEffect(() => {
    if (!s) return
    document.title = `${s.title} · ${document.title.split(' · ').pop()}`
    rememberPage(`/sermons/${id}`, s.title)
  }, [s, id])
  if (error) return <div className={ui.page}><ErrorBar error={error} /></div>
  if (!s) return <Loading />
  return (
    <div className={ui.page}>
      <div><Button appearance="transparent" icon={<ArrowLeftRegular />} onClick={() => go('/sermons')}>Sermons</Button></div>
      <PageHeader title={s.title} intro={[s.speaker, day(s.preached_on), s.unit.name, s.series?.name].filter(Boolean).join(' · ')}
        actions={o && <Button onClick={() => setEditing(true)}>Change</Button>} />
      <div className={ui.row}>
        {s.is_published ? <Badge appearance="tint" color="success">Public</Badge> : <Badge appearance="tint" color="subtle">Not public</Badge>}
        {s.public_url && <a href={s.public_url} target="_blank" rel="noreferrer">Its public page</a>}
        {s.video && <a href={s.video} target="_blank" rel="noreferrer">Open the recording</a>}
      </div>
      {s.scripture && <p style={{ margin: 0, fontWeight: 600 }}>{s.scripture}</p>}
      <ErrorBar error={fetchFailed} />
      {s.file_url ? <>
        <video controls preload="metadata" playsInline src={s.file_url} style={{ width: '100%', maxWidth: 800, aspectRatio: '16 / 9', background: '#000', borderRadius: 8 }} />
        {s.recording_note && <span className={ui.muted}>{s.recording_note}</span>}
      </>
      : s.video_provider === 'own' ? <div className={ui.row}>
        <span className={ui.muted}>{s.recording_note ?? 'The recording is on its way.'}</span>
        {o && s.recording_note && !s.recording_note.startsWith('Fetching') && <Button size="small" onClick={async () => {
          setFetchFailed(null)
          try { await post(`/api/sermons/${s.id}/fetch-recording`, {}); setTick((x) => x + 1) } catch (e) { setFetchFailed(e) }
        }}>Fetch it again</Button>}
        {s.recording_note?.startsWith('Fetching') && <Button size="small" appearance="subtle" onClick={() => setTick((x) => x + 1)}>Look again</Button>}
      </div>
      : s.embed ? <div style={{ position: 'relative', aspectRatio: '16 / 9', maxWidth: 800, background: '#000', borderRadius: 8, overflow: 'hidden' }}>
        <iframe src={s.embed} title={s.title} allowFullScreen referrerPolicy="strict-origin-when-cross-origin"
          allow="accelerometer; encrypted-media; gyroscope; picture-in-picture; fullscreen" style={{ position: 'absolute', inset: 0, width: '100%', height: '100%', border: 0 }} />
      </div> : <p className={ui.muted} style={{ margin: 0 }}>{s.has_video ? 'The recording cannot play here until the Cloudflare address is set in the public pages settings.' : 'No recording.'}</p>}
      {s.summary && <p style={{ margin: 0, whiteSpace: 'pre-wrap' }}>{s.summary}</p>}
      {s.notes && <Card title="Notes"><div style={{ whiteSpace: 'pre-wrap' }}>{s.notes}</div></Card>}
      {o && editing && <SermonDialog o={o} sermon={s} onClose={() => setEditing(false)} onSaved={() => setTick((x) => x + 1)} />}
    </div>
  )
}
