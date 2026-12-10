import { Button, Select } from '@fluentui/react-components'
import { PrintRegular } from '@fluentui/react-icons'
import { Card, useLoad } from '@washeeb/zionex-office-ui'
import { useState } from 'react'
import { get, post } from '../../api'
import { printSheet } from '../../components/sheet'
import { ErrorBar, useUi } from '../../components/ui'
import { money } from '../events/Events'
import type { Named } from '../messages/types'
import { RecordGift, SendDialog, useGivingOptions } from './Gifts'
import { TakePledge } from './Pledges'

type Statement = { member: string; number: number | null; year: number; currency: string; total_minor: number; church: string
  funds: { fund: string; amount_minor: number }[]; gifts: { given_on: string; fund: string; amount_minor: number; method: string; receipt_no: string | null; reversal: boolean }[] }

const day = (d: string) => new Date(`${d}T12:00:00`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' })

/** A member's giving for a year on their page: totals per fund, the printable statement, recording a gift or pledge. */
export function MemberGiving({ member, record }: { member: Named; record: boolean }) {
  const ui = useUi()
  const now = new Date().getFullYear()
  const [year, setYear] = useState(now)
  const [tick, setTick] = useState(0)
  const [adding, setAdding] = useState<'gift' | 'pledge' | 'send' | null>(null)
  const [sent, setSent] = useState(false)
  const { data: o } = useGivingOptions()
  const { data: s, error } = useLoad(() => get<Statement>(`/api/members/${member.id}/statement?year=${year}`), [member.id, year, tick])
  const print = () => s && printSheet(`Giving statement ${s.year}`, [s.church, `${s.member}`, `Total: ${money(s.total_minor, s.currency)}`],
    ['Date', 'Fund', 'Amount', 'How', 'Receipt'],
    [...s.gifts.map((g) => [day(g.given_on), g.fund, money(g.amount_minor, s.currency), g.reversal ? 'Reversal' : g.method, g.receipt_no ?? '']),
      ...s.funds.map((f) => ['', `Total ${f.fund}`, money(f.amount_minor, s.currency), '', ''])])
  return (
    <Card title="Giving" actions={<div className={ui.row}>
      <Select aria-label="Year" size="small" value={String(year)} onChange={(_, x) => setYear(Number(x.value))}>
        {[now, now - 1, now - 2, now - 3].map((y) => <option key={y} value={y}>{y}</option>)}
      </Select>
      {s && s.gifts.length > 0 && <Button size="small" icon={<PrintRegular />} onClick={print}>Statement</Button>}
      {record && s && s.gifts.length > 0 && <Button size="small" onClick={() => { setSent(false); setAdding('send') }}>Send statement…</Button>}
      {record && o && o.funds.some((f) => f.is_active) && <Button size="small" onClick={() => setAdding('gift')}>Record a gift</Button>}
      {record && o && o.funds.some((f) => f.is_active) && <Button size="small" onClick={() => setAdding('pledge')}>Pledge</Button>}
    </div>}>
      <ErrorBar error={error} />
      {sent && <p role="status" style={{ marginTop: 0 }}>The {year} statement is on its way.</p>}
      {adding === 'send' && <SendDialog title={`Send the ${year} statement`} typed={false} onClose={() => setAdding(null)}
        onSend={async (channel) => { await post(`/api/members/${member.id}/send-statement`, { channel, year }); setSent(true) }} />}
      {s && (s.gifts.length === 0 ? <p className={ui.muted} style={{ margin: 0 }}>No giving recorded in {year}.</p> : (
        <div className={ui.form}>
          <strong>{money(s.total_minor, s.currency)} in {year}</strong>
          {s.funds.map((f) => <span key={f.fund}>{f.fund}: {money(f.amount_minor, s.currency)}</span>)}
        </div>
      ))}
      {adding === 'gift' && o && <RecordGift options={o} member={member} onClose={() => setAdding(null)} onSaved={() => setTick((x) => x + 1)} />}
      {adding === 'pledge' && o && <TakePledge funds={o.funds.filter((f) => f.is_active)} currency={o.currency} member={member} onClose={() => setAdding(null)}
        onSaved={() => setTick((x) => x + 1)} />}
    </Card>
  )
}
