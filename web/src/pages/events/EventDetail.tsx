import { Badge, Button, Checkbox, Field, Input, Select, Tab, TabList, Table, TableBody, TableCell, TableHeader, TableHeaderCell, TableRow } from '@fluentui/react-components'
import { ArrowLeftRegular, SearchRegular } from '@fluentui/react-icons'
import { Card, DataTable, Figures, Pager, rememberPage, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useCallback, useEffect, useRef, useState } from 'react'
import { get, patch, post } from '../../api'
import { ErrorBar, FormDialog, ListBar, Loading, PageHeader, ReasonDialog, useUi } from '../../components/ui'
import { go } from '../../router'
import type { EventFull, EventRegistrationRow, EventTicket, MemberRow } from '../../types'
import { EventDialog, StatusBadge, money, when } from './Events'

type Dialog = 'edit' | 'cancel' | 'register' | { ticket: EventTicket | null } | { pay: EventRegistrationRow } | { drop: EventRegistrationRow }
  | { refund: EventRegistrationRow } | null

/** One event: its tickets, who registered, payment at the desk and check-in at the door. */
export function EventDetail({ id }: { id: string }) {
  const ui = useUi()
  const [e, setE] = useState<EventFull | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [dialog, setDialog] = useState<Dialog>(null)
  const [tick, setTick] = useState(0)
  const load = useCallback(() => get<EventFull>(`/api/events/${id}`).then(setE).catch(setError), [id])
  useEffect(() => { void load() }, [load, tick])
  const title = e?.title
  useEffect(() => {
    if (!title) return
    document.title = `${title} · ${document.title.split(' · ').pop()}`
    rememberPage(`/events/${id}`, title)
  }, [title, id])
  if (!e) return error ? <ErrorBar error={error} /> : <Loading />
  const changed = () => setTick((t) => t + 1)
  const act = async (fn: () => Promise<unknown>) => { setError(null); try { await fn(); changed() } catch (x) { setError(x) } }
  const currency = e.tickets[0]?.currency ?? ''
  const open = e.status !== 'cancelled'

  return (
    <div className={ui.page}>
      <div><Button appearance="subtle" icon={<ArrowLeftRegular />} onClick={() => go('/events')}>Events</Button></div>
      <PageHeader title={e.title} intro={`${when(e.starts_at)}${e.ends_at ? ` to ${when(e.ends_at)}` : ''} · ${e.unit.name}${e.venue ? ` · ${e.venue}` : ''}`}
        actions={<div className={ui.row}>
          <StatusBadge e={e} />
          {e.can.register && <Button appearance="primary" onClick={() => setDialog('register')}>Register someone</Button>}
          {e.can.manage && e.status === 'draft' && <Button appearance="primary" onClick={() => void act(() => post(`/api/events/${e.id}/publish`))}>Publish</Button>}
          {e.can.manage && open && <Button onClick={() => setDialog('edit')}>Change</Button>}
          {e.can.manage && open && <Button onClick={() => setDialog('cancel')}>Cancel the event</Button>}
        </div>} />
      <ErrorBar error={error} />
      {e.status === 'cancelled' && <p><strong>Cancelled:</strong> {e.cancel_reason}</p>}
      {e.status === 'draft' && <p className={ui.muted}>A draft: only those who plan events here see it. Publish it to take registrations.</p>}
      {e.figures && (
        <Figures items={[
          { label: 'Seats taken', value: e.capacity ? `${e.figures.confirmed} of ${e.capacity}` : e.figures.confirmed },
          { label: 'Came in', value: e.figures.checked_in },
          ...(e.waitlist ? [{ label: 'Waiting', value: e.figures.waiting }] : []),
          ...(e.tickets.some((t) => t.price_minor > 0) ? [{ label: 'Paid', value: money(e.figures.paid_minor, currency) },
            { label: 'Not paid yet', value: e.figures.unpaid, tone: e.figures.unpaid ? 'warning' : undefined }] : []),
          ...(e.figures.to_refund ? [{ label: 'To give back', value: e.figures.to_refund, tone: 'danger' }] : []),
        ]} />
      )}
      {e.description && <Card title="About it"><p style={{ whiteSpace: 'pre-wrap', margin: 0 }}>{e.description}</p></Card>}
      {e.registration && (
        <Card title="Tickets" actions={e.can.manage && open ? <Button size="small" onClick={() => setDialog({ ticket: null })}>Add a ticket</Button> : undefined}>
          <Table size="small" className={ui.wide}>
            <TableHeader><TableRow><TableHeaderCell>Ticket</TableHeaderCell><TableHeaderCell>Price</TableHeaderCell><TableHeaderCell>Seats</TableHeaderCell><TableHeaderCell /></TableRow></TableHeader>
            <TableBody>{e.tickets.map((t) => (
              <TableRow key={t.id}>
                <TableCell>{t.name}{!t.is_active && <> <Badge appearance="tint">No longer offered</Badge></>}</TableCell>
                <TableCell>{t.price_minor ? money(t.price_minor, t.currency) : 'Free'}</TableCell>
                <TableCell>{t.taken !== null ? `${t.taken}${t.capacity ? ` of ${t.capacity}` : ''}` : (t.capacity ?? '')}</TableCell>
                <TableCell>{e.can.manage && open && <Button size="small" appearance="subtle" onClick={() => setDialog({ ticket: t })}>Change</Button>}</TableCell>
              </TableRow>
            ))}</TableBody>
          </Table>
        </Card>
      )}
      {e.can.checkin && e.status === 'published' && e.registration && <Door event={e} onDone={changed} />}
      {e.can.checkin && e.registration && <Registrations event={e} tick={tick} onPay={(r) => setDialog({ pay: r })} onDrop={(r) => setDialog({ drop: r })}
        onRefund={(r) => setDialog({ refund: r })} onCheckIn={(r) => void act(() => post(`/api/event-registrations/${r.id}/check-in`))} />}

      {dialog === 'edit' && <EventDialog event={e} onClose={() => setDialog(null)} onSaved={changed} />}
      <ReasonDialog open={dialog === 'cancel'} title={`Cancel ${e.title}`} submit="Cancel the event" onClose={() => setDialog(null)}
        what="Everyone registered stays listed; paid tickets show as money to give back."
        onSubmit={async (reason) => { await post(`/api/events/${e.id}/cancel`, { reason }); changed() }} />
      {dialog === 'register' && <RegisterDialog event={e} onClose={() => setDialog(null)} onSaved={changed} />}
      {dialog && typeof dialog === 'object' && 'ticket' in dialog && <TicketDialog event={e} ticket={dialog.ticket} onClose={() => setDialog(null)} onSaved={changed} />}
      {dialog && typeof dialog === 'object' && 'pay' in dialog && <PayDialog event={e} r={dialog.pay} onClose={() => setDialog(null)} onSaved={changed} />}
      {dialog && typeof dialog === 'object' && 'drop' in dialog && <DropDialog r={dialog.drop} onClose={() => setDialog(null)} onSaved={changed} />}
      <ReasonDialog open={!!dialog && typeof dialog === 'object' && 'refund' in dialog} title="Money given back" submit="Save" onClose={() => setDialog(null)}
        what="Say how and when it was given back."
        onSubmit={async (note) => { if (dialog && typeof dialog === 'object' && 'refund' in dialog) await post(`/api/event-registrations/${dialog.refund.id}/refunded`, { note }); changed() }} />
    </div>
  )
}

/** At the door: type or scan the code on someone's confirmation, and let them in. */
function Door({ event, onDone }: { event: EventFull; onDone: () => void }) {
  const ui = useUi()
  const [code, setCode] = useState('')
  const [found, setFound] = useState<EventRegistrationRow | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [done, setDone] = useState('')
  const look = async () => {
    setError(null); setFound(null); setDone('')
    try { setFound(await get<EventRegistrationRow>(`/api/events/${event.id}/code?code=${encodeURIComponent(code.trim())}`)) } catch (x) { setError(x) }
  }
  const admit = async () => {
    if (!found) return
    setError(null)
    try { await post(`/api/event-registrations/${found.id}/check-in`); setDone(`${found.name} is in (${found.seats} ${found.seats === 1 ? 'seat' : 'seats'}).`); setFound(null); setCode(''); onDone() } catch (x) { setError(x) }
  }
  return (
    <Card title="At the door">
      <form className={ui.row} onSubmit={(x) => { x.preventDefault(); void look() }}>
        <Field label="Code on their confirmation"><Input value={code} onChange={(_, d) => setCode(d.value.toUpperCase())} maxLength={10} autoComplete="off" /></Field>
        <Button type="submit" icon={<SearchRegular />} disabled={code.trim().length < 4}>Find</Button>
      </form>
      <ErrorBar error={error} />
      {done && <p role="status"><strong>{done}</strong></p>}
      {found && (
        <div className={ui.row}>
          <span><strong>{found.name}</strong> · {found.ticket.name} · {found.seats} {found.seats === 1 ? 'seat' : 'seats'} · {found.reference}
            {found.status !== 'confirmed' && <> · <Badge color="danger">{found.status === 'waiting' ? 'Waiting list' : 'Cancelled'}</Badge></>}
            {found.amount_minor > 0 && !found.paid_at && <> · <Badge color="warning">Not paid: {money(found.amount_minor, found.currency)}</Badge></>}
            {found.checked_in_at && <> · came in {new Date(found.checked_in_at).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' })}</>}</span>
          {found.status === 'confirmed' && !found.checked_in_at && <Button appearance="primary" onClick={() => void admit()}>Let them in</Button>}
        </div>
      )}
    </Card>
  )
}

function Registrations({ event, tick, onPay, onDrop, onRefund, onCheckIn }: {
  event: EventFull; tick: number; onPay: (r: EventRegistrationRow) => void; onDrop: (r: EventRegistrationRow) => void
  onRefund: (r: EventRegistrationRow) => void; onCheckIn: (r: EventRegistrationRow) => void
}) {
  const ui = useUi()
  const [status, setStatus] = useState('all')
  const [q, setQ] = useState('')
  const [page, setPage] = useState(1)
  const [per, setPer] = useState(50)
  const params = new URLSearchParams({ status, ...(q ? { q } : {}) })
  const { data, loading, error } = useLoad(() => get<{ rows: EventRegistrationRow[]; total: number }>(`/api/events/${event.id}/registrations?${params}&page=${page}&per_page=${per}`),
    [params.toString(), page, per, tick])
  const manage = event.can.manage
  const live = event.status === 'published'
  const paidTickets = event.tickets.some((t) => t.price_minor > 0)
  const columns: Column<EventRegistrationRow>[] = [
    { key: 'ref', label: 'No.', render: (r) => r.reference },
    { key: 'name', label: 'Name', render: (r) => (r.member_id
      ? <a href={`/app/members/${r.member_id}`} onClick={(x) => { x.preventDefault(); go(`/members/${r.member_id}`) }}>{r.name}</a> : r.name) },
    { key: 'phone', label: 'Phone', render: (r) => r.phone ?? '' },
    { key: 'ticket', label: 'Ticket', render: (r) => `${r.ticket.name} × ${r.seats}` },
    { key: 'status', label: 'Status', render: (r) => (r.status === 'waiting' ? <Badge appearance="tint" color="warning">Waiting</Badge>
      : r.status === 'cancelled' ? <Badge appearance="tint" color="danger">Cancelled</Badge>
      : r.checked_in_at ? <Badge appearance="tint" color="success">Came in</Badge> : 'Registered') },
    ...(paidTickets ? [{ key: 'paid', label: 'Paid', render: (r: EventRegistrationRow) => (r.amount_minor === 0 ? 'Free'
      : r.refunded_at ? 'Given back' : r.paid_at ? `${money(r.amount_minor, r.currency)} · ${r.receipt_no}` : `Owes ${money(r.amount_minor, r.currency)}`) }] : []),
    { key: 'code', label: 'Code', render: (r) => <code>{r.code}</code> },
    { key: 'act', label: '', render: (r) => (
      <div className={ui.row}>
        {manage && r.status === 'confirmed' && r.amount_minor > 0 && !r.paid_at && <Button size="small" onClick={() => onPay(r)}>Take payment</Button>}
        {live && r.status === 'confirmed' && !r.checked_in_at && !(r.amount_minor > 0 && !r.paid_at) && <Button size="small" onClick={() => onCheckIn(r)}>Let in</Button>}
        {r.receipt_no && <Button size="small" appearance="subtle" onClick={() => printReceipt(event, r)}>Receipt</Button>}
        {manage && r.status !== 'cancelled' && !r.checked_in_at && <Button size="small" appearance="subtle" onClick={() => onDrop(r)}>Cancel</Button>}
        {manage && r.paid_at && !r.refunded_at && (r.status === 'cancelled' || event.status === 'cancelled') && <Button size="small" appearance="subtle" onClick={() => onRefund(r)}>Given back</Button>}
      </div>) },
  ]
  return (
    <Card title="Registrations">
      <ErrorBar error={error} />
      <TabList selectedValue={status} onTabSelect={(_, d) => { setStatus(String(d.value)); setPage(1) }} size="small">
        <Tab value="all">Registered</Tab>
        {event.waitlist && <Tab value="waiting">Waiting list</Tab>}
        {paidTickets && <Tab value="unpaid">Not paid</Tab>}
        <Tab value="in">Came in</Tab>
        <Tab value="cancelled">Cancelled</Tab>
        {paidTickets && <Tab value="refund">To give back</Tab>}
      </TabList>
      <ListBar q={q} onQ={(v) => { setQ(v); setPage(1) }} label="Find by name, phone, code or receipt" name="registrations" total={data?.total ?? null}
        exportList="registrations" exportQuery={`event=${event.id}&${params}`} />
      <DataTable label="Registrations" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={860}
        empty={q ? 'Nobody matches.' : 'Nobody here yet.'} />
      {data && data.total > 0 && <Pager page={page} per={per} total={data.total} options={[25, 50, 100, 200]} onPage={setPage} onPer={(n) => { setPer(n); setPage(1) }} />}
    </Card>
  )
}

function RegisterDialog({ event, onClose, onSaved }: { event: EventFull; onClose: () => void; onSaved: () => void }) {
  const ui = useUi()
  const tickets = event.tickets.filter((t) => t.is_active)
  const [ticket, setTicket] = useState(tickets[0]?.id ?? '')
  const [seats, setSeats] = useState('1')
  const [member, setMember] = useState<MemberRow | null>(null)
  const [q, setQ] = useState('')
  const [found, setFound] = useState<MemberRow[]>([])
  const [other, setOther] = useState({ name: '', phone: '', email: '' })
  const [done, setDone] = useState<EventRegistrationRow | null>(null)
  // Once registered, the dialog stays to show the door code; the form's own close after saving is skipped.
  const saved = useRef(false)
  useEffect(() => {
    if (q.trim().length < 2) { setFound([]); return }
    const t = setTimeout(() => { void get<{ rows: MemberRow[] }>(`/api/members?q=${encodeURIComponent(q.trim())}&per_page=6`).then((r) => setFound(r.rows)).catch(() => setFound([])) }, 250)
    return () => clearTimeout(t)
  }, [q])
  const t = tickets.find((x) => x.id === ticket)
  if (done) {
    return (
      <FormDialog open title={done.status === 'waiting' ? 'On the waiting list' : 'Registered'} submit="Done" cancel={false} onClose={() => { onSaved(); onClose() }} onSubmit={async () => undefined}>
        <p><strong>{done.name}</strong> · {done.ticket.name} × {done.seats} · {done.reference}</p>
        <p>Their code for the door: <strong style={{ fontSize: 24, letterSpacing: 4 }}>{done.code}</strong></p>
        {done.amount_minor > 0 && <p>To pay: <strong>{money(done.amount_minor, done.currency)}</strong>. {event.can.manage ? 'Take it from the list of registrations.' : 'Someone who plans the event takes the payment.'}</p>}
        {done.email && <p className={ui.muted}>A confirmation went to {done.email}.</p>}
      </FormDialog>
    )
  }
  return (
    <FormDialog open title={`Register for ${event.title}`} submit="Register" onClose={() => { if (!saved.current) onClose() }}
      onSubmit={async () => {
        const body = { ticket_id: ticket, seats: Number(seats), ...(member ? { member_id: member.id } : other) }
        const r = await post<EventRegistrationRow>(`/api/events/${event.id}/registrations`, body)
        saved.current = true
        setDone(r)
      }}>
      <Field label="Ticket" required>
        <Select value={ticket} onChange={(_, x) => setTicket(x.value)}>
          {tickets.map((x) => <option key={x.id} value={x.id}>{x.name} · {x.price_minor ? money(x.price_minor, x.currency) : 'Free'}</option>)}
        </Select>
      </Field>
      <Field label="Seats" hint={t && t.price_minor ? `Total ${money(t.price_minor * (Number(seats) || 0), t.currency)}` : undefined}>
        <Input type="number" min={1} max={20} value={seats} onChange={(_, x) => setSeats(x.value)} />
      </Field>
      {member ? <p>For <strong>{member.name}</strong> ({member.unit.name}) <Button size="small" appearance="subtle" onClick={() => setMember(null)}>Someone else</Button></p> : (
        <>
          <Field label="A member" hint="Or fill in the name below for someone who is not a member.">
            <Input contentBefore={<SearchRegular />} value={q} onChange={(_, x) => setQ(x.value)} placeholder="Name, number or phone" />
          </Field>
          {found.map((m) => (
            <div key={m.id} className={ui.row}>
              <Button size="small" onClick={() => setMember(m)}>Choose</Button>
              <span>{m.name} <span className={ui.muted}>· {m.reference} · {m.unit.name}</span></span>
            </div>
          ))}
          <Field label="Name"><Input value={other.name} onChange={(_, x) => setOther({ ...other, name: x.value })} maxLength={150} /></Field>
          <Field label="Phone"><Input type="tel" value={other.phone} onChange={(_, x) => setOther({ ...other, phone: x.value })} maxLength={30} /></Field>
          <Field label="E-mail" hint="The confirmation and their code go here."><Input type="email" value={other.email} onChange={(_, x) => setOther({ ...other, email: x.value })} maxLength={150} /></Field>
        </>
      )}
    </FormDialog>
  )
}

function TicketDialog({ event, ticket, onClose, onSaved }: { event: EventFull; ticket: EventTicket | null; onClose: () => void; onSaved: () => void }) {
  const [name, setName] = useState(ticket?.name ?? '')
  const [price, setPrice] = useState(ticket ? (ticket.price_minor / 100).toFixed(2) : '0.00')
  const [capacity, setCapacity] = useState(ticket?.capacity ? String(ticket.capacity) : '')
  const [active, setActive] = useState(ticket?.is_active ?? true)
  return (
    <FormDialog open title={ticket ? `Change the ${ticket.name} ticket` : 'Add a ticket'} submit="Save" onClose={onClose}
      onSubmit={async () => {
        const minor = Math.round(Number(price.replace(/,/g, '')) * 100)
        if (!Number.isFinite(minor) || minor < 0) throw new Error('Give a price of 0 (free) or more.')
        const body = { name, price_minor: minor, capacity: capacity ? Number(capacity) : null }
        if (ticket) await patch(`/api/event-tickets/${ticket.id}`, { ...body, is_active: active }); else await post(`/api/events/${event.id}/tickets`, body)
        onSaved()
      }}>
      <Field label="Name" required hint="General, Adult, Child, With meals, VIP…"><Input value={name} onChange={(_, x) => setName(x.value)} maxLength={100} /></Field>
      <Field label={`Price (${ticket?.currency ?? event.tickets[0]?.currency ?? ''})`} hint="0 for free. It cannot change once someone holds the ticket.">
        <Input inputMode="decimal" value={price} onChange={(_, x) => setPrice(x.value)} />
      </Field>
      <Field label="Seats on this ticket" hint="Leave empty to share the event's seats."><Input type="number" min={1} value={capacity} onChange={(_, x) => setCapacity(x.value)} /></Field>
      {ticket && <Checkbox label="Still offered" checked={active} onChange={(_, x) => setActive(!!x.checked)} />}
    </FormDialog>
  )
}

function PayDialog({ event, r, onClose, onSaved }: { event: EventFull; r: EventRegistrationRow; onClose: () => void; onSaved: () => void }) {
  const [by, setBy] = useState('cash')
  const [ref, setRef] = useState('')
  const [link, setLink] = useState<{ url?: string; error?: string } | null>(null)
  const makeLink = () => {
    post<{ url: string }>(`/api/event-registrations/${r.id}/pay-link`).then((x) => setLink({ url: x.url }))
      .catch((e: unknown) => setLink({ error: e instanceof Error ? e.message : 'The link could not be made.' }))
  }
  return (
    <FormDialog open title={`Payment from ${r.name}`} submit="Record the payment" onClose={onClose}
      onSubmit={async () => {
        const paid = await post<EventRegistrationRow>(`/api/event-registrations/${r.id}/pay`, { paid_by: by, reference: ref || null })
        onSaved()
        printReceipt(event, paid)
      }}>
      <p><strong>{money(r.amount_minor, r.currency)}</strong> for {r.ticket.name} × {r.seats}. The whole amount, paid now.</p>
      <Field label="Paid by" required>
        <Select value={by} onChange={(_, x) => setBy(x.value)}>{Object.entries(event.paid_by).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</Select>
      </Field>
      <Field label={by === 'momo' ? 'Transaction reference' : 'Reference'} required={by === 'momo'}><Input value={ref} onChange={(_, x) => setRef(x.value)} maxLength={100} /></Field>
      <div>
        <Button size="small" onClick={makeLink}>Or let them pay online…</Button>
        {link?.error && <p role="alert">{link.error}</p>}
        {link?.url && <>
          <p>Send them this link (it works for 14 days). Once the provider confirms the payment, the ticket shows as paid by itself.</p>
          <Input readOnly value={link.url} aria-label="Pay link" style={{ width: '100%' }} onFocus={(e) => e.target.select()} />
          <Button size="small" onClick={() => void navigator.clipboard?.writeText(link.url ?? '')}>Copy the link</Button>
        </>}
      </div>
    </FormDialog>
  )
}

function DropDialog({ r, onClose, onSaved }: { r: EventRegistrationRow; onClose: () => void; onSaved: () => void }) {
  const [reason, setReason] = useState('')
  const [refunded, setRefunded] = useState(false)
  return (
    <FormDialog open title={`Cancel ${r.name}'s registration`} submit="Cancel it" onClose={onClose}
      onSubmit={async () => { await post(`/api/event-registrations/${r.id}/cancel`, { reason, refunded }); onSaved() }}>
      <p>Their seats go to the first on the waiting list who fits.</p>
      <Field label="Reason (kept in the audit trail)" required><Input value={reason} onChange={(_, x) => setReason(x.value)} maxLength={255} /></Field>
      {r.paid_at && <Checkbox label={`The ${money(r.amount_minor, r.currency)} was given back`} checked={refunded} onChange={(_, x) => setRefunded(!!x.checked)} />}
    </FormDialog>
  )
}

/**
 * A small receipt for the printer, from a hidden frame on the page: no pop-up window, which browsers may block
 * (this runs after the server has answered, not straight from the click). Built from elements, so no name can turn into markup.
 */
export function printReceipt(event: EventFull, r: EventRegistrationRow) {
  const frame = document.createElement('iframe')
  frame.setAttribute('aria-hidden', 'true')
  frame.title = 'Receipt'
  Object.assign(frame.style, { position: 'fixed', width: '0', height: '0', border: '0', right: '0', bottom: '0' })
  document.body.append(frame)
  const w = frame.contentWindow
  const doc = frame.contentDocument
  if (!w || !doc) { frame.remove(); return }
  doc.title = `Receipt ${r.receipt_no ?? ''}`
  const style = doc.createElement('style')
  style.textContent = 'body{font:14px system-ui,sans-serif;margin:24px;color:#111}h1{font-size:18px;margin:0 0 4px}p{margin:4px 0}.total{font-size:18px;font-weight:700;margin-top:12px}'
  doc.head.append(style)
  const line = (text: string, cls?: string) => { const p = doc.createElement('p'); p.textContent = text; if (cls) p.className = cls; doc.body.append(p) }
  const h = doc.createElement('h1'); h.textContent = document.title.split(' · ').pop() ?? ''; doc.body.append(h)
  line(`Receipt ${r.receipt_no ?? ''}`)
  line(r.paid_at ? new Date(r.paid_at).toLocaleString('en-GB') : '')
  line(`${event.title}, ${when(event.starts_at)}`)
  line(`For: ${r.name} (${r.reference})`)
  line(`${r.ticket.name} × ${r.seats}`)
  line(`Paid by ${(event.paid_labels ?? event.paid_by)[r.paid_by ?? ''] ?? r.paid_by ?? ''}${r.payment_ref ? `, ref. ${r.payment_ref}` : ''}`)
  line(money(r.amount_minor, r.currency), 'total')
  line(`Door code: ${r.code}`)
  w.addEventListener('afterprint', () => frame.remove())
  setTimeout(() => frame.remove(), 120000)
  w.focus()
  w.print()
}
