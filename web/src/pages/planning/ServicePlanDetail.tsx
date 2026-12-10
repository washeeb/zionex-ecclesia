import { Badge, Button, Field, Input, Select, Table, TableBody, TableCell, TableHeader, TableHeaderCell, TableRow, Textarea } from '@fluentui/react-components'
import { ArrowDownRegular, ArrowLeftRegular, ArrowUpRegular, PrintRegular } from '@fluentui/react-icons'
import { Card, rememberPage } from '@washeeb/zionex-office-ui'
import { useCallback, useEffect, useState } from 'react'
import { get, patch, post } from '../../api'
import { printSheet } from '../../components/sheet'
import { ErrorBar, FormDialog, Loading, PageHeader, ReasonDialog, useUi } from '../../components/ui'
import { go } from '../../router'
import type { PlanFull, PlanItem, SongRow } from '../../types'
import { MemberSearch } from './MemberSearch'
import { longDay } from './ServicePlans'

/** One service's plan: theme, readings, the order of service and who serves that day. */
export function ServicePlanDetail({ id }: { id: string }) {
  const ui = useUi()
  const [p, setP] = useState<PlanFull | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [dialog, setDialog] = useState<'details' | 'remove' | { item: PlanItem | null } | null>(null)
  const load = useCallback(() => get<PlanFull>(`/api/service-plans/${id}`).then(setP).catch(setError), [id])
  useEffect(() => { void load() }, [load])
  const name = p ? `${p.title}, ${longDay(p.held_on)}` : ''
  useEffect(() => {
    if (!name) return
    document.title = `${name} · ${document.title.split(' · ').pop()}`
    rememberPage(`/service-plans/${id}`, name)
  }, [name, id])
  if (!p) return error ? <ErrorBar error={error} /> : <Loading />
  const act = async (fn: () => Promise<unknown>) => { setError(null); try { await fn(); await load() } catch (e) { setError(e) } }
  const who = (i: PlanItem) => i.member?.name ?? i.led_by ?? ''
  const total = p.items.reduce((n, i) => n + (i.minutes ?? 0), 0)
  const print = () => printSheet(`${p.title}, ${longDay(p.held_on)}`, [`${p.unit.name}${p.starts_at ? ` · ${p.starts_at}` : ''}`,
    p.theme ? `Theme: ${p.theme}` : '', p.readings ? `Readings: ${p.readings}` : ''], ['', 'Part', 'Led by', 'Minutes'],
    p.items.map((i) => [String(i.position), `${i.kind_label}: ${i.title}${i.song?.key ? ` (${i.song.key})` : ''}${i.notes ? ` · ${i.notes}` : ''}`, who(i), i.minutes ? String(i.minutes) : '']))

  return (
    <div className={ui.page}>
      <div><Button appearance="subtle" icon={<ArrowLeftRegular />} onClick={() => go('/service-plans')}>Service plans</Button></div>
      <PageHeader title={p.title} intro={`${longDay(p.held_on)}${p.starts_at ? `, ${p.starts_at}` : ''} · ${p.unit.name}`}
        actions={<div className={ui.row}>
          {p.status === 'draft' ? <Badge appearance="tint" color="warning">Draft</Badge> : <Badge appearance="tint" color="success">Ready</Badge>}
          {p.can.manage && <Button appearance="primary" onClick={() => setDialog({ item: null })}>Add a part</Button>}
          {p.can.manage && <Button onClick={() => setDialog('details')}>Theme and details</Button>}
          <Button icon={<PrintRegular />} onClick={print} disabled={p.items.length === 0}>Print</Button>
        </div>} />
      <ErrorBar error={error} />
      {(p.theme || p.readings || p.notes) && (
        <Card title="Theme and readings">
          {p.theme && <p><strong>Theme:</strong> {p.theme}</p>}
          {p.readings && <p><strong>Readings:</strong> {p.readings}</p>}
          {p.notes && <p style={{ whiteSpace: 'pre-wrap' }}>{p.notes}</p>}
        </Card>
      )}
      <Card title={`Order of service${total ? ` (about ${total} minutes)` : ''}`}>
        {p.items.length === 0 ? (
          <div className={ui.row}>
            <span className={ui.muted}>Nothing yet.</span>
            {p.can.manage && p.previous && <Button onClick={() => void act(() => post(`/api/service-plans/${p.id}/copy`, { from_id: p.previous!.id }))}>
              Start from {p.previous.title}, {longDay(p.previous.held_on)}</Button>}
          </div>
        ) : (
          <Table size="small" className={ui.wide}>
            <TableHeader><TableRow><TableHeaderCell style={{ width: 40 }} /><TableHeaderCell>Part</TableHeaderCell><TableHeaderCell>Led by</TableHeaderCell>
              <TableHeaderCell style={{ width: 80 }}>Minutes</TableHeaderCell><TableHeaderCell /></TableRow></TableHeader>
            <TableBody>{p.items.map((i, n) => (
              <TableRow key={i.id}>
                <TableCell>{i.position}</TableCell>
                <TableCell><span className={ui.muted}>{i.kind_label}:</span> <strong>{i.title}</strong>{i.song?.key && <span className={ui.muted}> · key {i.song.key}</span>}
                  {i.notes && <div className={ui.muted}>{i.notes}</div>}</TableCell>
                <TableCell>{who(i)}</TableCell>
                <TableCell>{i.minutes ?? ''}</TableCell>
                <TableCell>{p.can.manage && <div className={ui.row}>
                  <Button size="small" appearance="subtle" icon={<ArrowUpRegular />} aria-label={`Move ${i.title} up`} disabled={n === 0}
                    onClick={() => void act(() => post(`/api/plan-items/${i.id}/move`, { by: -1 }))} />
                  <Button size="small" appearance="subtle" icon={<ArrowDownRegular />} aria-label={`Move ${i.title} down`} disabled={n === p.items.length - 1}
                    onClick={() => void act(() => post(`/api/plan-items/${i.id}/move`, { by: 1 }))} />
                  <Button size="small" appearance="subtle" onClick={() => setDialog({ item: i })}>Change</Button>
                  <Button size="small" appearance="subtle" onClick={() => void act(() => post(`/api/plan-items/${i.id}/remove`))}>Remove</Button>
                </div>}</TableCell>
              </TableRow>
            ))}</TableBody>
          </Table>
        )}
      </Card>
      <Card title="Serving that day">
        {p.serving.length === 0 ? <p className={ui.muted}>Nobody is on a rota at {p.unit.name} that day. Rotas are under Services → Rotas.</p>
          : p.serving.map((s) => (
            <div key={s.id}>
              <a href={`/app/rotas/${s.rota_id}`} onClick={(e) => { e.preventDefault(); go(`/rotas/${s.rota_id}`) }}>{s.rota}</a>: {s.member}
              {s.duty && <span className={ui.muted}> · {s.duty}</span>}
              {s.status === 'declined' && <> <Badge appearance="tint" color="danger">Cannot come</Badge></>}
              {s.status === 'confirmed' && <> <Badge appearance="tint" color="success">Confirmed</Badge></>}
            </div>
          ))}
      </Card>
      {p.can.manage && <div><Button appearance="subtle" onClick={() => setDialog('remove')}>Remove this plan</Button></div>}

      {dialog === 'details' && <DetailsDialog p={p} onClose={() => setDialog(null)} onSaved={() => void load()} />}
      {dialog && typeof dialog === 'object' && <ItemDialog plan={p} item={dialog.item} onClose={() => setDialog(null)} onSaved={() => void load()} />}
      <ReasonDialog open={dialog === 'remove'} title="Remove this plan" submit="Remove it" onClose={() => setDialog(null)}
        what="The plan and its order of service go. The audit trail keeps a note of it."
        onSubmit={async (reason) => { await post(`/api/service-plans/${p.id}/remove`, { reason }); go('/service-plans') }} />
    </div>
  )
}

function DetailsDialog({ p, onClose, onSaved }: { p: PlanFull; onClose: () => void; onSaved: () => void }) {
  const [d, setD] = useState({ title: p.title, starts_at: p.starts_at ?? '', theme: p.theme ?? '', readings: p.readings ?? '', notes: p.notes ?? '', status: p.status })
  const set = (k: keyof typeof d) => (_: unknown, x: { value: string }) => setD({ ...d, [k]: x.value })
  return (
    <FormDialog open title="Theme and details" submit="Save" onClose={onClose}
      onSubmit={async () => { await patch(`/api/service-plans/${p.id}`, { ...d, starts_at: d.starts_at || null }); onSaved() }}>
      <Field label="Service" required><Input value={d.title} onChange={set('title')} maxLength={100} /></Field>
      <Field label="Starts at"><Input type="time" value={d.starts_at} onChange={set('starts_at')} /></Field>
      <Field label="Theme"><Input value={d.theme} onChange={set('theme')} maxLength={200} /></Field>
      <Field label="Readings" hint="Psalm 23; John 14:1-6"><Input value={d.readings} onChange={set('readings')} maxLength={200} /></Field>
      <Field label="Notes"><Textarea value={d.notes} onChange={set('notes')} /></Field>
      <Field label="State">
        <Select value={d.status} onChange={set('status')}><option value="draft">Draft: still being planned</option><option value="ready">Ready</option></Select>
      </Field>
    </FormDialog>
  )
}

function ItemDialog({ plan, item, onClose, onSaved }: { plan: PlanFull; item: PlanItem | null; onClose: () => void; onSaved: () => void }) {
  const [kind, setKind] = useState(item?.kind ?? 'song')
  const [title, setTitle] = useState(item && !item.song ? item.title : '')
  const [song, setSong] = useState(item?.song?.id ?? '')
  const [songs, setSongs] = useState<SongRow[]>([])
  const [member, setMember] = useState(item?.member ?? null)
  const [ledBy, setLedBy] = useState(item?.led_by ?? '')
  const [minutes, setMinutes] = useState(item?.minutes != null ? String(item.minutes) : '')
  const [notes, setNotes] = useState(item?.notes ?? '')
  useEffect(() => { void get<{ rows: SongRow[] }>('/api/songs').then((r) => setSongs(r.rows)).catch(() => setSongs([])) }, [])
  return (
    <FormDialog open title={item ? 'Change this part' : 'Add a part'} submit="Save" onClose={onClose}
      onSubmit={async () => {
        const body = { kind, title: kind === 'song' && song ? null : title, song_id: kind === 'song' ? song || null : null, member_id: member?.id ?? null,
          led_by: member ? null : ledBy || null, minutes: minutes === '' ? null : Number(minutes), notes: notes || null }
        if (item) await patch(`/api/plan-items/${item.id}`, body); else await post(`/api/service-plans/${plan.id}/items`, body)
        onSaved()
      }}>
      <Field label="What" required>
        <Select value={kind} onChange={(_, x) => setKind(x.value)}>{Object.entries(plan.kinds).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select>
      </Field>
      {kind === 'song' && (
        <Field label="Song" hint={songs.length ? 'From the song library, or give a title below.' : 'The song library is empty: give the title below, or add songs under Services → Songs.'}>
          <Select value={song} onChange={(_, x) => setSong(x.value)}>
            <option value="">Not in the library</option>
            {songs.map((s) => <option key={s.id} value={s.id}>{s.title}{s.song_key ? ` (${s.song_key})` : ''}</option>)}
          </Select>
        </Field>
      )}
      {!(kind === 'song' && song) && <Field label="Title" hint="Opening prayer, Sermon title, Hebrews 11…"><Input value={title} onChange={(_, x) => setTitle(x.value)} maxLength={150} /></Field>}
      <MemberSearch url={`/api/service-plans/${plan.id}/people`} label="Led by a member" value={member} onChange={setMember} />
      {!member && <Field label="Or led by" hint="A guest minister, the choir…"><Input value={ledBy} onChange={(_, x) => setLedBy(x.value)} maxLength={100} /></Field>}
      <Field label="Minutes"><Input type="number" min={0} max={600} value={minutes} onChange={(_, x) => setMinutes(x.value)} /></Field>
      <Field label="Notes"><Input value={notes} onChange={(_, x) => setNotes(x.value)} maxLength={255} /></Field>
    </FormDialog>
  )
}
