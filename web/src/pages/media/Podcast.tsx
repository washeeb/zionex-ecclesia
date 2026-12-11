import { Badge, Button, Checkbox, Field, Input, MessageBar, MessageBarBody, MessageBarTitle, Radio, RadioGroup, Select, Textarea } from '@fluentui/react-components'
import { AddRegular } from '@fluentui/react-icons'
import { Card, DataTable, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useCallback, useEffect, useRef, useState } from 'react'
import { api, patch, post, put } from '../../api'
import { ErrorBar, FormDialog, PageHeader, ReasonDialog, useUi } from '../../components/ui'
import { clearQuery, useQuery } from '../../router'
import { day } from '../care/Care'

type Settings = {
  mode: 'zoe' | 'host'; is_open: boolean; title: string | null; author: string | null; description: string | null; language: string; category: string
  subcategory: string | null; explicit: boolean; owner_name: string | null; owner_email: string | null; host_feed_url: string | null; apple_url: string | null
  spotify_url: string | null; other_url: string | null; has_artwork: boolean
}
type Episode = {
  id: string; title: string; description: string | null; sermon: { id: string; title: string } | null; duration_seconds: number | null; audio_bytes: number
  season: number | null; episode: number | null; is_published: boolean; published_at: string | null; audio_url: string
}
type PodcastData = {
  settings: Settings; categories: Record<string, string[]>; feed_url: string; page_url: string; artwork_url: string | null; upload_limit_bytes: number; upload_wanted_bytes: number
  sermons: { id: string; title: string; preached_on: string; speaker: string }[]; episodes: Episode[]
}

const mb = (n: number) => (n < 1024 * 1024 ? `${Math.max(1, Math.round(n / 1024))} KB` : `${Math.round(n / 1024 / 1024)} MB`)
const length = (s: number | null) => (s ? (s >= 3600 ? `${Math.floor(s / 3600)}:${String(Math.floor(s / 60) % 60).padStart(2, '0')}` : `${Math.floor(s / 60)}`) + ':' + String(s % 60).padStart(2, '0') : '')

/** How long a sound file plays, read by the browser before it is sent (the server has no audio tools). */
function durationOf(file: File): Promise<number | null> {
  return new Promise((resolve) => {
    if (typeof URL.createObjectURL !== 'function') { resolve(null); return }
    const url = URL.createObjectURL(file)
    const audio = document.createElement('audio')
    const done = (v: number | null) => { URL.revokeObjectURL(url); resolve(v) }
    audio.preload = 'metadata'
    audio.onloadedmetadata = () => done(Number.isFinite(audio.duration) && audio.duration > 0 ? Math.round(audio.duration) : null)
    audio.onerror = () => done(null)
    setTimeout(() => done(null), 8000)
    audio.src = url
  })
}

/** The show: how it is kept, what Apple and Spotify show, and whether the feed is open. */
function SettingsDialog({ p, onClose, onSaved }: { p: PodcastData; onClose: () => void; onSaved: () => void }) {
  const ui = useUi()
  const [d, setD] = useState({ ...p.settings })
  const [error, setError] = useState<unknown>(null)
  const [stamp, setStamp] = useState(0)
  const picker = useRef<HTMLInputElement>(null)
  const text = (k: keyof Settings) => ({ value: (d[k] as string | null) ?? '', onChange: (_: unknown, x: { value: string }) => setD({ ...d, [k]: x.value }) })
  const upload = async (file: File | undefined) => {
    if (!file) return
    setError(null)
    const body = new FormData()
    body.append('artwork', file)
    try { await post('/api/podcast/artwork', body); setD({ ...d, has_artwork: true }); setStamp(Date.now()) } catch (e) { setError(e) }
  }
  return (
    <FormDialog open title="The podcast" submit="Save" onClose={onClose} onSubmit={async () => {
      const { has_artwork: _, ...body } = d
      await put('/api/podcast/settings', body)
      onSaved()
    }}>
      <ErrorBar error={error} />
      <RadioGroup value={d.mode} onChange={(_, x) => setD({ ...d, mode: x.value as 'zoe' | 'host' })}>
        <Radio value="zoe" label="Kept by Zoe: the audio stays on the church's server, with the feed Apple Podcasts and Spotify read" />
        <Radio value="host" label="Through a podcast host (Buzzsprout, Podbean, Spotify for Creators…): Zoe only links to it" />
      </RadioGroup>
      <Field label="Name of the show" required={d.mode === 'zoe'}><Input {...text('title')} maxLength={150} /></Field>
      {d.mode === 'zoe' && <>
        <Field label="By" required hint="Shown under the name, such as the church's name."><Input {...text('author')} maxLength={150} /></Field>
        <Field label="What it is about" required><Textarea {...text('description')} maxLength={4000} /></Field>
        <div className={ui.row}>
          <Field label="Category"><Select value={d.category} onChange={(_, x) => setD({ ...d, category: x.value, subcategory: null })}>
            {Object.keys(p.categories).map((c) => <option key={c}>{c}</option>)}</Select></Field>
          <Field label="Under"><Select value={d.subcategory ?? ''} onChange={(_, x) => setD({ ...d, subcategory: x.value || null })}>
            <option value="">None</option>{(p.categories[d.category] ?? []).map((c) => <option key={c}>{c}</option>)}</Select></Field>
          <Field label="Language"><Input {...text('language')} maxLength={10} style={{ maxWidth: '6rem' }} /></Field>
        </div>
        <div className={ui.row}>
          <Field label="Owner's name"><Input {...text('owner_name')} maxLength={150} /></Field>
          <Field label="Owner's e-mail" required hint="Apple and Spotify send their messages here. It is in the feed, so anyone can read it."><Input type="email" {...text('owner_email')} maxLength={150} /></Field>
        </div>
        <Checkbox checked={d.explicit} onChange={(_, x) => setD({ ...d, explicit: x.checked === true })} label="Has explicit content" />
        <Field label="Artwork" required hint="Square, 1400 to 3000 pixels a side, JPEG or PNG.">
          <div className={ui.row}>
            {d.has_artwork && p.artwork_url && <img src={`${p.artwork_url}&s=${stamp}`} alt="The podcast's artwork" style={{ width: 72, height: 72, borderRadius: 6 }} />}
            <input ref={picker} type="file" accept="image/png,image/jpeg" hidden aria-label="Choose the artwork" onChange={(e) => { void upload(e.target.files?.[0]); e.target.value = '' }} />
            <Button onClick={() => picker.current?.click()}>{d.has_artwork ? 'Change the artwork' : 'Add the artwork'}</Button>
          </div>
        </Field>
      </>}
      {d.mode === 'host' && <Field label="The host's feed address" hint="Optional: for those who add the feed to their app themselves."><Input {...text('host_feed_url')} maxLength={500} /></Field>}
      <Field label="In Apple Podcasts" hint={d.mode === 'zoe' ? 'Once Apple has taken the feed, paste the show\'s Apple Podcasts link.' : undefined}><Input {...text('apple_url')} maxLength={500} placeholder="https://podcasts.apple.com/…" /></Field>
      <Field label="In Spotify"><Input {...text('spotify_url')} maxLength={500} placeholder="https://open.spotify.com/show/…" /></Field>
      <Field label="Elsewhere" hint="The host's own page, or another app."><Input {...text('other_url')} maxLength={500} /></Field>
      <Checkbox checked={d.is_open} onChange={(_, x) => setD({ ...d, is_open: x.checked === true })}
        label={d.mode === 'zoe' ? 'Open the podcast: the feed and the podcast page answer' : 'Show the podcast page with these links'} />
    </FormDialog>
  )
}

/** Add an episode (with its audio) or change one. */
function EpisodeDialog({ p, episode, onClose, onSaved }: { p: PodcastData; episode?: Episode; onClose: () => void; onSaved: () => void }) {
  const ui = useUi()
  const [file, setFile] = useState<File | null>(null)
  const [d, setD] = useState({ title: episode?.title ?? '', description: episode?.description ?? '', sermon_id: episode?.sermon?.id ?? '',
    season: episode?.season ? String(episode.season) : '', episode: episode?.episode ? String(episode.episode) : '', is_published: episode?.is_published ?? true })
  const [progress, setProgress] = useState<string | null>(null)
  return (
    <FormDialog open title={episode ? `Change ${episode.title}` : 'Add an episode'} submit={episode ? 'Save' : 'Add it'} onClose={onClose} onSubmit={async () => {
      const body = { ...d, sermon_id: d.sermon_id || null, season: d.season || null, episode: d.episode || null }
      if (episode) { await patch(`/api/podcast/episodes/${episode.id}`, body); onSaved(); return }
      if (!file) throw new Error('Choose the audio file.')
      if (file.size > p.upload_limit_bytes) throw new Error(`The file is ${mb(file.size)}; this server takes up to ${mb(p.upload_limit_bytes)}. Export it at a lower quality (64 to 96 kbps is plenty for speech).`)
      setProgress('Reading how long it plays…')
      const seconds = await durationOf(file)
      const form = new FormData()
      form.append('audio', file)
      Object.entries(body).forEach(([k, v]) => { if (v !== null && v !== '') form.append(k, typeof v === 'boolean' ? (v ? '1' : '0') : String(v)) })
      if (seconds) form.append('duration_seconds', String(seconds))
      setProgress(`Sending ${mb(file.size)}…`)
      try { await post('/api/podcast/episodes', form) } finally { setProgress(null) }
      onSaved()
    }}>
      {!episode && <Field label="Audio" required hint={`MP3 or M4A, up to ${mb(p.upload_limit_bytes)}.`}>
        <input type="file" accept="audio/mpeg,audio/mp4,audio/x-m4a,.mp3,.m4a" aria-label="Audio file" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
      </Field>}
      <Field label="From a sermon" hint="Its title, preacher and summary fill the episode in, unless you type your own.">
        <Select value={d.sermon_id} onChange={(_, x) => setD({ ...d, sermon_id: x.value })}>
          <option value="">None</option>{p.sermons.map((s) => <option key={s.id} value={s.id}>{s.title} · {s.speaker} · {day(s.preached_on)}</option>)}
        </Select>
      </Field>
      <Field label="Title"><Input value={d.title} onChange={(_, x) => setD({ ...d, title: x.value })} maxLength={200} /></Field>
      <Field label="About this episode"><Textarea value={d.description} onChange={(_, x) => setD({ ...d, description: x.value })} rows={4} /></Field>
      <div className={ui.row}>
        <Field label="Season"><Input inputMode="numeric" value={d.season} onChange={(_, x) => setD({ ...d, season: x.value })} style={{ maxWidth: '6rem' }} /></Field>
        <Field label="Episode number"><Input inputMode="numeric" value={d.episode} onChange={(_, x) => setD({ ...d, episode: x.value })} style={{ maxWidth: '6rem' }} /></Field>
      </div>
      <Checkbox checked={d.is_published} onChange={(_, x) => setD({ ...d, is_published: x.checked === true })} label="Published: in the feed and on the podcast page" />
      {progress && <p className={ui.muted} role="status" style={{ margin: 0 }}>{progress}</p>}
    </FormDialog>
  )
}

/** The church's podcast: the show and its episodes. */
export function PodcastPage() {
  const ui = useUi()
  const query = useQuery()
  const [tick, setTick] = useState(0)
  const refresh = useCallback(() => setTick((x) => x + 1), [])
  const [dialog, setDialog] = useState<null | 'settings' | 'new' | { edit: Episode } | { remove: Episode }>(null)
  useEffect(() => { if (query.get('new')) { setDialog('new'); clearQuery() } }, [query])
  const { data: p, loading, error } = useLoad(() => api<PodcastData>('GET', '/api/podcast'), [tick])
  const s = p?.settings
  const columns: Column<Episode>[] = [
    { key: 'title', label: 'Episode', render: (e) => <>{e.title}{e.sermon && <div className={ui.muted}>From the sermon {e.sermon.title}</div>}
      <audio controls preload="none" src={e.audio_url} style={{ display: 'block', width: 260, height: 32, marginTop: 4 }} aria-label={`Play ${e.title}`} /></> },
    { key: 'when', label: 'Published', render: (e) => (e.is_published && e.published_at ? day(e.published_at.slice(0, 10)) : <Badge appearance="tint" color="subtle">Not published</Badge>) },
    { key: 'len', label: 'Length', render: (e) => length(e.duration_seconds) },
    { key: 'size', label: 'Size', render: (e) => mb(e.audio_bytes) },
    { key: 'act', label: '', render: (e) => <div className={ui.row}>
      <Button size="small" appearance="subtle" onClick={() => setDialog({ edit: e })}>Change</Button>
      <Button size="small" appearance="subtle" onClick={() => setDialog({ remove: e })}>Remove…</Button>
    </div> },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Podcast" intro="Sermons and teaching as a podcast, for Apple Podcasts, Spotify and other podcast apps."
        actions={p && <div className={ui.row}>
          {s?.mode === 'zoe' && <Button appearance="primary" icon={<AddRegular />} onClick={() => setDialog('new')}>Add an episode</Button>}
          <Button onClick={() => setDialog('settings')}>The podcast…</Button>
        </div>} />
      <ErrorBar error={error} />
      {p && s?.mode === 'zoe' && p.upload_limit_bytes < p.upload_wanted_bytes && <MessageBar intent="warning"><MessageBarBody>
        <MessageBarTitle>This server takes uploads up to {mb(p.upload_limit_bytes)} only</MessageBarTitle>
        Zoe is set for {mb(p.upload_wanted_bytes)}, and a sermon is often 30 to 60 MB. Ask whoever looks after the server to raise PHP's
        upload_max_filesize and post_max_size (and the web server's upload limit, such as nginx client_max_body_size) to at least {mb(p.upload_wanted_bytes)}.
        Zoe sets them itself where PHP runs through PHP-FPM or Apache; this server does not take that.
      </MessageBarBody></MessageBar>}
      {p && s && <Card title={s.title || 'Not set up yet'}>
        <div style={{ display: 'grid', gap: 6 }}>
          <div className={ui.row}>
            {s.is_open ? <Badge appearance="tint" color="success">Open</Badge> : <Badge appearance="tint" color="subtle">Shut</Badge>}
            <span>{s.mode === 'zoe' ? 'Kept by Zoe' : 'Through a podcast host'}</span>
          </div>
          {s.mode === 'zoe' && <span>The feed for Apple Podcasts, Spotify and other apps: <a href={p.feed_url} target="_blank" rel="noreferrer">{p.feed_url}</a></span>}
          <span>The podcast page: <a href={p.page_url} target="_blank" rel="noreferrer">{p.page_url}</a></span>
          {s.mode === 'zoe' && !s.apple_url && !s.spotify_url && <span className={ui.muted}>Once the feed is open, give its address to Apple Podcasts Connect and Spotify for Creators. When they have taken it, paste the show's links in the podcast settings.</span>}
        </div>
      </Card>}
      {s?.mode === 'zoe' && <div className={ui.card}>
        <DataTable label="Episodes" columns={columns} rows={p?.episodes ?? []} loading={loading} minWidth={640} empty="No episodes yet." />
      </div>}
      {p && dialog === 'settings' && <SettingsDialog p={p} onClose={() => setDialog(null)} onSaved={refresh} />}
      {p && dialog === 'new' && <EpisodeDialog p={p} onClose={() => setDialog(null)} onSaved={refresh} />}
      {p && dialog && typeof dialog === 'object' && 'edit' in dialog && <EpisodeDialog p={p} episode={dialog.edit} onClose={() => setDialog(null)} onSaved={refresh} />}
      {dialog && typeof dialog === 'object' && 'remove' in dialog && <ReasonDialog open title={`Remove ${dialog.remove.title}`} what="Why is it removed? Its audio file is deleted; the audit trail keeps that it was there."
        submit="Remove it" onClose={() => setDialog(null)} onSubmit={async (reason) => { await api('DELETE', `/api/podcast/episodes/${dialog.remove.id}`, { reason }); refresh() }} />}
    </div>
  )
}
