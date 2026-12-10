import { Button, Field, Input, MessageBar, MessageBarBody, Radio, RadioGroup, Select, Switch, Textarea } from '@fluentui/react-components'
import { Card } from '@washeeb/zionex-office-ui'
import { useEffect, useState } from 'react'
import { get, put, post } from '../../api'
import { ErrorBar, Loading, PageHeader, useUi } from '../../components/ui'

type Settings = {
  sms_provider: string | null; sms_sender: string | null; country_code: string; audience_rule: string; ready: boolean
  providers: Record<string, string>; keys: Record<string, Record<string, { label: string; saved: string | null }>>
  audience_rules: Record<string, string>; email_ready: boolean; mail_from: string | null
}

/** Where each provider keeps what this page asks for, and what to know about it. */
const HELP: Record<string, string> = {
  hubtel: 'From the Hubtel business account: SMS → API keys (Client ID and secret). Hubtel only answers servers whose internet (IP) address is on the account\'s allow-list: add this server\'s address there.',
  arkesel: 'From the Arkesel dashboard: SMS API → API key. The sender name must be approved in Sender ID Management first.',
  mnotify: 'From the BMS (mNotify) dashboard: API key. This way only reaches numbers in Ghana, Senegal, Côte d\'Ivoire and the account\'s own country.',
  twilio: 'From the Twilio console: Account SID and Auth token. The sender is a Twilio number (+…), a Messaging Service (MG…), or an approved sender name.',
}

/** The church's SMS provider and its keys, the country for local numbers, and who gets messages. */
export function MessageSettingsPage() {
  const ui = useUi()
  const [s, setS] = useState<Settings | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [d, setD] = useState({ sms_provider: '', sms_sender: '', country_code: '233', audience_rule: 'not_refused' })
  const [keys, setKeys] = useState<Record<string, string>>({})
  const [saved, setSaved] = useState(false)
  const [busy, setBusy] = useState(false)
  const load = (x: Settings) => {
    setS(x)
    setD({ sms_provider: x.sms_provider ?? '', sms_sender: x.sms_sender ?? '', country_code: x.country_code, audience_rule: x.audience_rule })
    setKeys({})
  }
  useEffect(() => { get<Settings>('/api/message-settings').then(load).catch(setError) }, [])
  if (!s) return error ? <div className={ui.page}><ErrorBar error={error} /></div> : <Loading />
  const fields = d.sms_provider ? s.keys[d.sms_provider] ?? {} : {}
  const save = async () => {
    setBusy(true)
    setError(null)
    setSaved(false)
    try {
      load(await put<Settings>('/api/message-settings', { ...d, sms_provider: d.sms_provider || null, keys }))
      setSaved(true)
    } catch (e) {
      setError(e)
    } finally {
      setBusy(false)
    }
  }
  return (
    <div className={ui.page}>
      <PageHeader title="Message settings" intro="The SMS provider the church pays for messages, who gets them, and the reminders sent by themselves. The keys are kept encrypted and never shown again." />
      <Card title="SMS provider">
        <div className={ui.form}>
          <Field label="Provider">
            <Select value={d.sms_provider} onChange={(_, x) => setD({ ...d, sms_provider: x.value })}>
              <option value="">None: no SMS</option>
              {Object.entries(s.providers).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
            </Select>
          </Field>
          {d.sms_provider && (
            <>
              <p className={ui.muted} style={{ margin: 0 }}>{HELP[d.sms_provider]}</p>
              {Object.entries(fields).map(([k, f]) => (
                <Field key={k} label={f.label} required={!f.saved} hint={f.saved ? `Saved (${f.saved}). Leave empty to keep it.` : undefined}>
                  <Input type="password" autoComplete="off" value={keys[k] ?? ''} onChange={(_, x) => setKeys({ ...keys, [k]: x.value })} />
                </Field>
              ))}
              <Field label="Sender name" required hint="What people see the SMS come from: up to 11 letters and digits, approved by the provider.">
                <Input value={d.sms_sender} onChange={(_, x) => setD({ ...d, sms_sender: x.value })} maxLength={d.sms_provider === 'twilio' ? 34 : 11} />
              </Field>
            </>
          )}
          <Field label="Country code" hint="For numbers written the local way (024…): 233 is Ghana.">
            <Input value={d.country_code} onChange={(_, x) => setD({ ...d, country_code: x.value })} maxLength={4} style={{ maxWidth: '8rem' }} />
          </Field>
        </div>
      </Card>
      <Card title="Who gets messages">
        <RadioGroup value={d.audience_rule} onChange={(_, x) => setD({ ...d, audience_rule: x.value })}>
          {Object.entries(s.audience_rules).map(([k, v]) => <Radio key={k} value={k} label={v} />)}
        </RadioGroup>
        <p className={ui.muted}>Members who said no to messages (on their record) never get one, and neither do numbers on the stop list.</p>
      </Card>
      <ErrorBar error={error} />
      {saved && <MessageBar intent="success"><MessageBarBody>Saved.</MessageBarBody></MessageBar>}
      <div className={ui.row}><Button appearance="primary" disabledFocusable={busy} onClick={() => void save()}>{busy ? 'Working…' : 'Save'}</Button></div>
      {s.ready && <Check provider={s.providers[s.sms_provider ?? ''] ?? 'The provider'} />}
      <ReminderCards smsReady={s.ready} />
      <Card title="E-mail">
        <p style={{ margin: 0 }}>{s.email_ready
          ? `E-mails go out from ${s.mail_from ?? 'the server\'s address'}, with the church's name, and replies go to the church's e-mail address (Church details).`
          : 'E-mail is not set up on this server: e-mails are only written to its log. Whoever runs the server fills in the mail settings (MAIL_ in the server\'s .env file).'}</p>
      </Card>
    </div>
  )
}

function Check({ provider }: { provider: string }) {
  const ui = useUi()
  const [number, setNumber] = useState('')
  const [result, setResult] = useState<string | null>(null)
  const [error, setError] = useState<unknown>(null)
  const run = async (f: () => Promise<string>) => {
    setResult(null)
    setError(null)
    try { setResult(await f()) } catch (e) { setError(e) }
  }
  return (
    <Card title="Check it works">
      <div className={ui.form}>
        <div className={ui.row} style={{ alignItems: 'end' }}>
          <Field label="Send a test SMS to"><Input type="tel" value={number} onChange={(_, x) => setNumber(x.value)} placeholder="024 000 0000" /></Field>
          <Button disabled={!number.trim()} onClick={() => void run(async () => (await post<{ result: string }>('/api/message-settings/test', { number })).result)}>Send a test</Button>
          <Button onClick={() => void run(async () => `${provider}: ${(await get<{ balance: string }>('/api/message-settings/balance')).balance}`)}>Check the credit</Button>
        </div>
        <ErrorBar error={error} />
        {result && <MessageBar intent="success"><MessageBarBody>{result}</MessageBarBody></MessageBar>}
      </div>
    </Card>
  )
}

type Reminder = { kind: string; name: string; about: string; is_on: boolean; channel: 'sms' | 'email'; days_before: number; send_time: string; body: string; last_run_on: string | null }

/** Rota, event and birthday reminders: each switched on by itself, written by the system each day at the set time. */
function ReminderCards({ smsReady }: { smsReady: boolean }) {
  const [data, setData] = useState<{ rows: Reminder[]; marks: Record<string, string[]> } | null>(null)
  const [tick, setTick] = useState(0)
  useEffect(() => { get<{ rows: Reminder[]; marks: Record<string, string[]> }>('/api/message-reminders').then(setData).catch(() => setData(null)) }, [tick])
  if (!data) return null
  return <>{data.rows.map((r) => <ReminderCard key={`${r.kind}-${tick}`} r={r} marks={data.marks[r.kind] ?? []} smsReady={smsReady} onSaved={() => setTick((x) => x + 1)} />)}</>
}

function ReminderCard({ r, marks, smsReady, onSaved }: { r: Reminder; marks: string[]; smsReady: boolean; onSaved: () => void }) {
  const ui = useUi()
  // Without an SMS provider, a reminder that is still off starts as an e-mail.
  const [d, setD] = useState(() => (!smsReady && !r.is_on && r.channel === 'sms' ? { ...r, channel: 'email' as const } : r))
  const [error, setError] = useState<unknown>(null)
  const [saved, setSaved] = useState(false)
  const save = async () => {
    setError(null)
    setSaved(false)
    try {
      await put(`/api/message-reminders/${r.kind}`, { is_on: d.is_on, channel: d.channel, days_before: d.days_before, send_time: d.send_time, body: d.body })
      setSaved(true)
      onSaved()
    } catch (e) { setError(e) }
  }
  const fills = ['{first_name}', '{name}', '{assembly}', '{church}', ...marks].join(', ')
  return (
    <Card title={r.name}>
      <div className={ui.form}>
        <p className={ui.muted} style={{ margin: 0 }}>{r.about}{r.last_run_on ? ` Last written on ${r.last_run_on}.` : ''}</p>
        <Switch label={d.is_on ? 'On' : 'Off'} checked={d.is_on} onChange={(_, x) => setD({ ...d, is_on: x.checked })} />
        <div className={ui.row}>
          <Field label="By">
            <Select value={d.channel} onChange={(_, x) => setD({ ...d, channel: x.value as 'sms' | 'email' })}>
              <option value="sms" disabled={!smsReady}>SMS</option><option value="email">E-mail</option>
            </Select>
          </Field>
          {r.kind !== 'birthday' && (
            <Field label="Days before"><Input type="number" min={0} max={14} value={String(d.days_before)} onChange={(_, x) => setD({ ...d, days_before: Number(x.value) })} style={{ maxWidth: '7rem' }} /></Field>
          )}
          <Field label="At"><Input type="time" value={d.send_time} onChange={(_, x) => setD({ ...d, send_time: x.value })} /></Field>
        </div>
        <Field label="Wording" hint={`Filled in for each person: ${fills}.`}>
          <Textarea value={d.body} onChange={(_, x) => setD({ ...d, body: x.value })} rows={3} maxLength={640} />
        </Field>
        <ErrorBar error={error} />
        {saved && <MessageBar intent="success"><MessageBarBody>Saved.</MessageBarBody></MessageBar>}
        <div className={ui.row}><Button onClick={() => void save()}>Save</Button></div>
      </div>
    </Card>
  )
}
