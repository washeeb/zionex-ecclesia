import { Badge, Button, Field, Input, Select, makeStyles, tokens } from '@fluentui/react-components'
import { Loader } from '@washeeb/zionex-office-ui'
import { useCallback, useEffect, useState } from 'react'
import { get, post } from '../api'
import { ZOE } from '../brand'
import { ErrorBar } from '../components/ui'
import { useCard } from './Frame'
import { payOn } from './Give'
import { money, when } from './money'
import type { MemberEvent } from './types'

const useStyles = makeStyles({
  h: { margin: 0, fontSize: tokens.fontSizeBase400, fontWeight: tokens.fontWeightSemibold },
  muted: { margin: 0, color: tokens.colorNeutralForeground3 },
  code: { margin: 0, fontSize: tokens.fontSizeHero800, fontWeight: tokens.fontWeightBold, letterSpacing: '0.12em', fontFamily: tokens.fontFamilyMonospace },
  row: { display: 'flex', gap: tokens.spacingHorizontalM, alignItems: 'flex-end', flexWrap: 'wrap' },
})

function EventCard({ e, payOnline, onChanged }: { e: MemberEvent; payOnline: boolean; onChanged: () => void }) {
  const s = useStyles()
  const card = useCard()
  const [ticket, setTicket] = useState(e.tickets[0]?.id ?? '')
  const [seats, setSeats] = useState('1')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<unknown>(null)
  const run = async (fn: () => Promise<void>) => {
    setBusy(true)
    setError(null)
    try {
      await fn()
    } catch (x) {
      setError(x)
      setBusy(false)
    }
  }
  const chosen = e.tickets.find((t) => t.id === ticket)
  const n = Math.max(1, Math.min(20, Number(seats) || 1))
  const mine = e.mine
  return (
    <section className={card} aria-label={e.title}>
      <div>
        <h2 className={s.h}>{e.title}</h2>
        <p className={s.muted}>{when(e.starts_at)}{e.venue ? ` · ${e.venue}` : ''}{e.place ? ` · ${e.place}` : ''}</p>
      </div>
      {e.description && <p style={{ margin: 0, whiteSpace: 'pre-line' }}>{e.description}</p>}
      <ErrorBar error={error} />
      {mine ? (
        <>
          {mine.status === 'waiting' ? <Badge color="warning" appearance="tint">On the waiting list</Badge> : (
            <div>
              <p className={s.muted}>Show this code at the door</p>
              <p className={s.code}>{mine.code}</p>
            </div>
          )}
          <p style={{ margin: 0 }}>{mine.ticket} × {mine.seats}{mine.amount_minor > 0 ? ` · ${money(mine.amount_minor, mine.currency)}` : ''}
            {mine.paid && <> · <Badge color="success" appearance="tint">Paid</Badge>{mine.receipt_no ? ` Receipt ${mine.receipt_no}` : ''}</>}</p>
          {mine.needs_payment && (payOnline
            ? <Button appearance="primary" disabled={busy} onClick={() => void run(async () => payOn((await post<{ checkout_url: string }>(`/my-api/registrations/${mine.id}/pay`)).checkout_url))}>
                Pay {money(mine.amount_minor, mine.currency)} now</Button>
            : <p className={s.muted}>Pay at the church before the event.</p>)}
        </>
      ) : !e.registration ? <p className={s.muted}>No registration needed.</p> : e.tickets.length === 0 ? <p className={s.muted}>Registration is not open yet.</p> : (
        <form onSubmit={(x) => { x.preventDefault(); void run(async () => { await post(`/my-api/events/${e.id}/register`, { ticket_id: ticket, seats: n }); onChanged() }) }}
          style={{ display: 'contents' }}>
          <div className={s.row}>
            <Field label="Ticket" style={{ flex: 1, minWidth: '160px' }}>
              <Select value={ticket} onChange={(_, d) => setTicket(d.value)}>
                {e.tickets.map((t) => <option key={t.id} value={t.id}>{t.name}{t.price_minor > 0 ? `, ${money(t.price_minor, t.currency)}` : /free/i.test(t.name) ? '' : ', free'}</option>)}
              </Select>
            </Field>
            <Field label="Seats" style={{ width: '90px' }}>
              <Input type="number" min={1} max={20} value={seats} onChange={(_, d) => setSeats(d.value)} />
            </Field>
          </div>
          {e.seats_left !== null && <p className={s.muted}>{e.seats_left === 0 ? (e.waitlist ? 'Full: you can join the waiting list.' : 'Full.') : `${e.seats_left} left.`}</p>}
          <Button type="submit" appearance="primary" disabled={busy || !ticket || (e.seats_left === 0 && !e.waitlist)}>
            {e.seats_left === 0 && e.waitlist ? 'Join the waiting list' : `Register${chosen && chosen.price_minor > 0 ? `, ${money(chosen.price_minor * n, chosen.currency)}` : ''}`}
          </Button>
        </form>
      )}
    </section>
  )
}

/** Events at the member's assembly and the places above it (part 11b): register, see the door code, pay a ticket. */
export function EventsPage() {
  const card = useCard()
  const [data, setData] = useState<{ pay_online: boolean; events: MemberEvent[] } | null>(null)
  const [error, setError] = useState<unknown>(null)
  const load = useCallback(() => { get<{ pay_online: boolean; events: MemberEvent[] }>('/my-api/events').then(setData).catch(setError) }, [])
  useEffect(load, [load])
  if (!data) return error ? <ErrorBar error={error} /> : <Loader variation={ZOE} />
  if (data.events.length === 0) return <section className={card}><p style={{ margin: 0 }}>No events coming up.</p></section>
  return <>{data.events.map((e) => <EventCard key={e.id} e={e} payOnline={data.pay_online} onChanged={load} />)}</>
}
