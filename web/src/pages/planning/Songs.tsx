import { Button, Checkbox, Field, Input, Textarea } from '@fluentui/react-components'
import { AddRegular } from '@fluentui/react-icons'
import { DataTable, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useEffect, useState } from 'react'
import { get, patch, post } from '../../api'
import { ErrorBar, FormDialog, ListBar, Loading, PageHeader, useUi } from '../../components/ui'
import type { SongRow } from '../../types'
import { longDay } from './ServicePlans'

type Song = { id: string; title: string; author: string | null; song_key: string | null; language: string | null; lyrics: string | null; notes: string | null; is_active: boolean }

/** The church's songs and hymns, with how often and when each was last sung. */
export function SongsPage() {
  const ui = useUi()
  const [q, setQ] = useState('')
  const [all, setAll] = useState(false)
  const [tick, setTick] = useState(0)
  const [open, setOpen] = useState<string | 'new' | null>(null)
  const params = new URLSearchParams({ ...(q ? { q } : {}), ...(all ? { all: '1' } : {}) })
  const { data, loading, error } = useLoad(() => get<{ rows: SongRow[]; can_keep: boolean }>(`/api/songs?${params}`), [params.toString(), tick])
  const columns: Column<SongRow>[] = [
    { key: 'title', label: 'Title', render: (s) => <Button appearance="transparent" style={{ padding: 0, minWidth: 0 }} onClick={() => setOpen(s.id)}>{s.title}</Button> },
    { key: 'author', label: 'Author', render: (s) => s.author ?? '' },
    { key: 'key', label: 'Key', render: (s) => s.song_key ?? '' },
    { key: 'lang', label: 'Language', render: (s) => s.language ?? '' },
    { key: 'uses', label: 'Sung', render: (s) => (s.uses ? `${s.uses}× · last ${longDay(s.last_used!)}` : 'Not yet') },
    { key: 'off', label: '', render: (s) => (s.is_active ? '' : <span className={ui.muted}>No longer sung</span>) },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Songs" intro="The songs and hymns the church sings, for planning services. How often each was sung comes from the service plans."
        actions={data?.can_keep && <Button appearance="primary" icon={<AddRegular />} onClick={() => setOpen('new')}>Add a song</Button>} />
      <ErrorBar error={error} />
      <ListBar q={q} onQ={setQ} label="Find a song" name="songs" total={data?.rows.length ?? null} exportList="songs" exportQuery={params.toString()}>
        <Checkbox label="Show songs no longer sung" checked={all} onChange={(_, x) => setAll(!!x.checked)} />
      </ListBar>
      <div className={ui.card}>
        <DataTable label="Songs" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={640}
          empty={q ? 'No song matches.' : 'No songs yet.'} />
      </div>
      {open && <SongDialog id={open === 'new' ? null : open} canKeep={!!data?.can_keep} onClose={() => setOpen(null)} onSaved={() => setTick((t) => t + 1)} />}
    </div>
  )
}

function SongDialog({ id, canKeep, onClose, onSaved }: { id: string | null; canKeep: boolean; onClose: () => void; onSaved: () => void }) {
  const [s, setS] = useState<Song | null>(id ? null : { id: '', title: '', author: null, song_key: null, language: null, lyrics: null, notes: null, is_active: true })
  useEffect(() => { if (id) void get<Song>(`/api/songs/${id}`).then(setS) }, [id])
  if (!s) return <FormDialog open title="Song" submit="Close" cancel={false} onClose={onClose} onSubmit={async () => undefined}><Loading /></FormDialog>
  const set = (k: keyof Song) => (_: unknown, x: { value: string }) => setS({ ...s, [k]: x.value })
  if (!canKeep) {
    return (
      <FormDialog open title={s.title} submit="Close" cancel={false} onClose={onClose} onSubmit={async () => undefined}>
        <p>{[s.author, s.song_key && `Key ${s.song_key}`, s.language].filter(Boolean).join(' · ')}</p>
        {s.lyrics && <p style={{ whiteSpace: 'pre-wrap' }}>{s.lyrics}</p>}
      </FormDialog>
    )
  }
  return (
    <FormDialog open title={id ? s.title : 'Add a song'} submit="Save" onClose={onClose}
      onSubmit={async () => { if (id) await patch(`/api/songs/${id}`, s); else await post('/api/songs', s); onSaved() }}>
      <Field label="Title" required><Input value={s.title} onChange={set('title')} maxLength={150} /></Field>
      <Field label="Author or composer"><Input value={s.author ?? ''} onChange={set('author')} maxLength={150} /></Field>
      <Field label="Key"><Input value={s.song_key ?? ''} onChange={set('song_key')} maxLength={10} /></Field>
      <Field label="Language" hint="English, Twi, Dagbani…"><Input value={s.language ?? ''} onChange={set('language')} maxLength={40} /></Field>
      <Field label="Words"><Textarea value={s.lyrics ?? ''} onChange={set('lyrics')} rows={8} /></Field>
      <Field label="Notes"><Input value={s.notes ?? ''} onChange={set('notes')} maxLength={255} /></Field>
      {id && <Checkbox label="Still sung" checked={s.is_active} onChange={(_, x) => setS({ ...s, is_active: !!x.checked })} />}
    </FormDialog>
  )
}
