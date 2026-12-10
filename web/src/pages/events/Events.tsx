import { Badge, Button, Checkbox, Field, Input, Select, Tab, TabList, Textarea } from '@fluentui/react-components'
import { AddRegular } from '@fluentui/react-icons'
import { DataTable, Pager, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useEffect, useState } from 'react'
import { get, patch, post } from '../../api'
import { ErrorBar, FormDialog, ListBar, PageHeader, useUi } from '../../components/ui'
import { clearQuery, go, useQuery } from '../../router'
import type { EventFull, EventRow } from '../../types'

export const money = (minor: number, currency: string) => `${currency} ${(minor / 100).toLocaleString('en-GB', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
export const when = (iso: string) => new Date(iso).toLocaleString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })
/** For a datetime-local box: the local day and time, without seconds or zone. */
const local = (iso: string | null) => {
  if (!iso) return ''
  const d = new Date(iso)
  return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16)
}

export function StatusBadge({ e }: { e: Pick<EventRow, 'status'> }) {
  return e.status === 'draft' ? <Badge appearance="tint" color="warning">Draft</Badge>
    : e.status === 'cancelled' ? <Badge appearance="tint" color="danger">Cancelled</Badge> : null
}

/** The church's events at the person's places (and the places above them): coming up, past, or all. */
export function EventsPage() {
  const ui = useUi()
  const query = useQuery()
  const [tab, setTab] = useState('upcoming')
  const [q, setQ] = useState('')
  const [page, setPage] = useState(1)
  const [per, setPer] = useState(50)
  const [planning, setPlanning] = useState(false)
  useEffect(() => { if (query.get('new')) { setPlanning(true); clearQuery() } }, [query])
  const params = new URLSearchParams({ when: tab, ...(q ? { q } : {}) })
  const { data, loading, error } = useLoad(() => get<{ rows: EventRow[]; total: number; can_plan: boolean }>(`/api/events?${params}&page=${page}&per_page=${per}`),
    [params.toString(), page, per])
  const columns: Column<EventRow>[] = [
    { key: 'when', label: 'When', render: (e) => when(e.starts_at) },
    { key: 'title', label: 'Event', render: (e) => <><a href={`/app/events/${e.id}`} onClick={(x) => { x.preventDefault(); go(`/events/${e.id}`) }}>{e.title}</a> <StatusBadge e={e} /></> },
    { key: 'unit', label: 'Place', render: (e) => e.unit.name },
    { key: 'venue', label: 'Venue', render: (e) => e.venue ?? '' },
    { key: 'seats', label: 'Registered', render: (e) => (e.registration ? `${e.taken ?? 0}${e.capacity ? ` of ${e.capacity}` : ''}${e.waiting ? ` · ${e.waiting} waiting` : ''}` : 'No registration') },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Events" intro="Conferences, camps, programmes and other events, with sign-ups and tickets when they need them."
        actions={data?.can_plan && <Button appearance="primary" icon={<AddRegular />} onClick={() => setPlanning(true)}>Plan an event</Button>} />
      <ErrorBar error={error} />
      <TabList selectedValue={tab} onTabSelect={(_, d) => { setTab(String(d.value)); setPage(1) }}>
        <Tab value="upcoming">Coming up</Tab><Tab value="past">Past</Tab><Tab value="all">All</Tab>
      </TabList>
      <ListBar q={q} onQ={(v) => { setQ(v); setPage(1) }} label="Find an event" name="events" total={data?.total ?? null} exportList="events" exportQuery={params.toString()} />
      <div className={ui.card}>
        <DataTable label="Events" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={720}
          empty={q ? 'No event matches.' : tab === 'upcoming' ? 'Nothing planned yet.' : 'No events.'} />
        {data && data.total > 0 && <Pager page={page} per={per} total={data.total} options={[25, 50, 100]} onPage={setPage} onPer={(n) => { setPer(n); setPage(1) }} />}
      </div>
      {planning && <EventDialog onClose={() => setPlanning(false)} onSaved={(id) => go(`/events/${id}`)} />}
    </div>
  )
}

/** Plan an event, or change one (when `event` is given). */
export function EventDialog({ event, onClose, onSaved }: { event?: EventFull; onClose: () => void; onSaved: (id: string) => void }) {
  const [places, setPlaces] = useState<{ id: string; name: string }[]>([])
  const [d, setD] = useState({
    unit_id: '', title: event?.title ?? '', description: event?.description ?? '', venue: event?.venue ?? '', starts_at: local(event?.starts_at ?? null),
    ends_at: local(event?.ends_at ?? null), registration: event?.registration ?? false, capacity: event?.capacity ? String(event.capacity) : '',
    waitlist: event?.waitlist ?? false, registration_closes_at: local(event?.registration_closes_at ?? null),
  })
  useEffect(() => {
    if (event) return
    void get<{ places: { id: string; name: string }[] }>('/api/events/options').then((o) => { setPlaces(o.places); setD((x) => ({ ...x, unit_id: x.unit_id || (o.places[0]?.id ?? '') })) })
  }, [event])
  const set = (k: keyof typeof d) => (_: unknown, x: { value: string }) => setD({ ...d, [k]: x.value })
  const iso = (v: string) => (v ? new Date(v).toISOString() : null)
  return (
    <FormDialog open title={event ? `Change ${event.title}` : 'Plan an event'} submit={event ? 'Save' : 'Plan it'} onClose={onClose}
      onSubmit={async () => {
        const body = { ...d, starts_at: iso(d.starts_at), ends_at: iso(d.ends_at), registration_closes_at: iso(d.registration_closes_at),
          capacity: d.capacity ? Number(d.capacity) : null, description: d.description || null, venue: d.venue || null }
        if (event) { await patch(`/api/events/${event.id}`, body); onSaved(event.id) } else {
          const { unit_id, ...rest } = body
          const r = await post<{ id: string }>('/api/events', { unit_id, ...rest }); onSaved(r.id)
        }
      }}>
      {!event && <Field label="At" required><Select value={d.unit_id} onChange={set('unit_id')}>{places.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</Select></Field>}
      <Field label="Title" required><Input value={d.title} onChange={set('title')} maxLength={150} /></Field>
      <Field label="Starts" required><Input type="datetime-local" value={d.starts_at} onChange={set('starts_at')} /></Field>
      <Field label="Ends"><Input type="datetime-local" value={d.ends_at} onChange={set('ends_at')} /></Field>
      <Field label="Venue"><Input value={d.venue} onChange={set('venue')} maxLength={200} /></Field>
      <Field label="About it"><Textarea value={d.description} onChange={set('description')} /></Field>
      <Checkbox label="People register (sign-ups, tickets)" checked={d.registration} onChange={(_, x) => setD({ ...d, registration: !!x.checked })} />
      {d.registration && (
        <>
          <Field label="Seats" hint="Leave empty for no limit."><Input type="number" min={1} value={d.capacity} onChange={set('capacity')} /></Field>
          {d.capacity && <Checkbox label="Keep a waiting list when it is full" checked={d.waitlist} onChange={(_, x) => setD({ ...d, waitlist: !!x.checked })} />}
          <Field label="Registration closes"><Input type="datetime-local" value={d.registration_closes_at} onChange={set('registration_closes_at')} /></Field>
        </>
      )}
    </FormDialog>
  )
}
