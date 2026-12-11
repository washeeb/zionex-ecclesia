import { Button, Field, Input, MessageBar, MessageBarBody, Select, makeStyles, tokens } from '@fluentui/react-components'
import { Loader } from '@washeeb/zionex-office-ui'
import { useCallback, useEffect, useState } from 'react'
import { get, post } from '../api'
import { ZOE } from '../brand'
import { ErrorBar } from '../components/ui'
import { useCard } from './Frame'
import { day, money, toMinor } from './money'
import { go, useQuery } from './nav'
import type { Giving, Payment } from './types'

const useStyles = makeStyles({
  h: { margin: 0, fontSize: tokens.fontSizeBase400, fontWeight: tokens.fontWeightSemibold },
  muted: { margin: 0, color: tokens.colorNeutralForeground3 },
  list: { margin: 0, padding: 0, listStyle: 'none', display: 'flex', flexDirection: 'column' },
  item: { display: 'flex', justifyContent: 'space-between', gap: tokens.spacingHorizontalM, paddingBlock: tokens.spacingVerticalS,
    borderBottom: `1px solid ${tokens.colorNeutralStroke2}`, ':last-child': { borderBottom: 'none' } },
  big: { margin: 0, fontSize: tokens.fontSizeHero700, fontWeight: tokens.fontWeightSemibold },
})

/** Sent to the provider's own payment page; it sends the member back to /my/payment. */
export async function payOn(url: string): Promise<void> {
  window.location.assign(url)
}

/** Giving in the member app (part 11b): by mobile money or card on the church's provider; the member's own history. */
export function GivePage() {
  const s = useStyles()
  const card = useCard()
  const [g, setG] = useState<Giving | null>(null)
  const [fund, setFund] = useState('')
  const [project, setProject] = useState('')
  const [amount, setAmount] = useState('')
  const [email, setEmail] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<unknown>(null)
  useEffect(() => { get<Giving>('/my-api/giving').then((x) => { setG(x); setFund(x.funds[0]?.id ?? '') }).catch(setError) }, [])
  if (!g) return error ? <ErrorBar error={error} /> : <Loader variation={ZOE} />
  const minor = toMinor(amount)
  const give = async () => {
    setBusy(true)
    setError(null)
    try {
      const r = await post<{ checkout_url: string }>('/my-api/give', { fund_id: fund, amount_minor: minor, project_id: project || null, email: email || null })
      await payOn(r.checkout_url)
    } catch (e) {
      setError(e)
      setBusy(false)
    }
  }
  return (
    <>
      <section className={card} aria-label="Give">
        <h2 className={s.h}>Give</h2>
        {!g.open ? <p className={s.muted}>Giving in the app is not open at the moment. You can still give at church.</p> : (
          <form onSubmit={(e) => { e.preventDefault(); void give() }} style={{ display: 'contents' }}>
            <ErrorBar error={error} />
            <Field label="What is it for?" required>
              <Select value={fund} onChange={(_, d) => setFund(d.value)}>
                {g.funds.map((f) => <option key={f.id} value={f.id}>{f.name}</option>)}
              </Select>
            </Field>
            {g.projects.length > 0 && (
              <Field label="Towards a project (optional)">
                <Select value={project} onChange={(_, d) => setProject(d.value)}>
                  <option value="">None</option>
                  {g.projects.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                </Select>
              </Field>
            )}
            <Field label={`Amount (${g.currency})`} required validationMessage={amount && minor === null ? 'Write an amount, such as 50 or 50.00.' : undefined}>
              <Input value={amount} onChange={(_, d) => setAmount(d.value)} inputMode="decimal" placeholder="0.00" />
            </Field>
            {g.needs_email && (
              <Field label="E-mail (for the payment receipt)" required>
                <Input type="email" value={email} onChange={(_, d) => setEmail(d.value)} autoComplete="email" />
              </Field>
            )}
            <Button type="submit" appearance="primary" disabled={busy || !fund || !minor || (g.needs_email && !email)}>Continue to pay</Button>
            <p className={s.muted}>You pay on {g.provider ?? 'the provider'}'s secure page, by mobile money or card. The gift goes on your church record with a receipt.</p>
          </form>
        )}
      </section>
      <section className={card} aria-label="Your giving">
        <h2 className={s.h}>Your giving</h2>
        <p className={s.muted}>This year</p>
        <p className={s.big}>{money(g.this_year_minor, g.currency)}</p>
        {g.gifts.length === 0 ? <p className={s.muted}>Nothing recorded yet.</p> : (
          <ul className={s.list}>
            {g.gifts.map((x) => (
              <li key={x.id} className={s.item}>
                <span>{day(x.given_on)} · {x.fund ?? 'Gift'}{x.receipt_no && <><br /><small className={s.muted}>Receipt {x.receipt_no}</small></>}</span>
                <strong>{money(x.amount_minor, x.currency)}</strong>
              </li>
            ))}
          </ul>
        )}
      </section>
    </>
  )
}

/** Where the provider sends the member back: Zoe asks the provider, then says what happened (part 11b). */
export function PaymentPage() {
  const s = useStyles()
  const card = useCard()
  const ref = useQuery().get('ref') ?? ''
  const [p, setP] = useState<Payment | null>(null)
  const [tries, setTries] = useState(0)
  const [error, setError] = useState<unknown>(ref ? null : new Error('This payment was not found.'))
  const check = useCallback(() => { if (ref) get<Payment>(`/my-api/payments/${encodeURIComponent(ref)}`).then(setP).catch(setError) }, [ref])
  useEffect(check, [check])
  // Mobile money can take a minute: ask again a few times while the provider is still waiting.
  useEffect(() => {
    if (p?.status !== 'pending' || tries >= 10) return
    const t = setTimeout(() => { setTries(tries + 1); check() }, 5000)
    return () => clearTimeout(t)
  }, [p, tries, check])
  return (
    <section className={card} aria-label="Payment">
      <h2 className={s.h}>Payment</h2>
      <ErrorBar error={error} />
      {!p && !error && <Loader variation={ZOE} />}
      {p?.status === 'paid' && (
        <MessageBar intent="success"><MessageBarBody>
          Thank you. Your {p.purpose === 'gift' ? (p.what ?? 'gift') : `ticket for ${p.what ?? 'the event'}`} of {money(p.amount_minor, p.currency)} has been received.
          {p.receipt_no && <> Receipt number {p.receipt_no}.</>}
        </MessageBarBody></MessageBar>
      )}
      {p?.status === 'pending' && (
        <p style={{ margin: 0 }}>Waiting for the payment provider to confirm {money(p.amount_minor, p.currency)}. If you approved it on your phone, it shows here within a few minutes.</p>
      )}
      {p?.status === 'mismatch' && <p style={{ margin: 0 }}>Your payment was received, but not for the amount expected. The church will look into it.</p>}
      {(p?.status === 'failed' || p?.status === 'expired') && <p style={{ margin: 0 }}>The payment did not go through, and nothing was taken. You can try again.</p>}
      {p && <p className={s.muted}>Reference {p.reference}</p>}
      {p?.status === 'pending' && <Button onClick={check}>Check again</Button>}
      <Button appearance="primary" onClick={() => go(p?.purpose === 'event' ? '/events' : '/give')}>{p?.purpose === 'event' ? 'Back to events' : 'Back to giving'}</Button>
    </section>
  )
}
