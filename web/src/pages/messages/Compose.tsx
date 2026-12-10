import { Button, Dropdown, Field, Input, MessageBar, MessageBarBody, Option, Radio, RadioGroup, Select, Textarea } from '@fluentui/react-components'
import { DismissRegular, SearchRegular } from '@fluentui/react-icons'
import { Card } from '@washeeb/zionex-office-ui'
import { useEffect, useMemo, useState } from 'react'
import { get, post } from '../../api'
import { ErrorBar, Loading, PageHeader, useUi } from '../../components/ui'
import { go, useQuery } from '../../router'
import type { Channel, ComposeOptions, Named, Preview } from './types'

type Person = { id: string; name: string; number: number; unit: string | null; phone: boolean; email: boolean }

/** For a datetime-local box: the local day and time, without seconds or zone. */
const local = (d: Date) => new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16)

/** Write an SMS or e-mail to members: who it is for, the words, and when it goes. */
export function ComposePage() {
  const ui = useUi()
  const query = useQuery()
  const channel: Channel = query.get('channel') === 'email' ? 'email' : 'sms'
  const [o, setO] = useState<ComposeOptions | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [unit, setUnit] = useState('')
  const [places, setPlaces] = useState<string[]>([])
  const [groups, setGroups] = useState<string[]>([])
  const [departments, setDepartments] = useState<string[]>([])
  const [stages, setStages] = useState<string[]>([])
  const [gender, setGender] = useState('')
  const [ageMin, setAgeMin] = useState('')
  const [ageMax, setAgeMax] = useState('')
  const [absent, setAbsent] = useState('')
  const [people, setPeople] = useState<Named[]>([])
  const [subject, setSubject] = useState('')
  const [body, setBody] = useState('')
  const [later, setLater] = useState(false)
  const [sendAt, setSendAt] = useState(() => local(new Date(Date.now() + 3600_000)))
  const [preview, setPreview] = useState<Preview | null>(null)
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    get<ComposeOptions>('/api/messages/options').then((x) => { setO(x); setUnit(x.places[0]?.id ?? '') }).catch(setError)
  }, [])
  // From a notice: its words become the message.
  const notice = query.get('notice')
  useEffect(() => {
    if (!notice) return
    void get<{ title: string; body: string }>(`/api/announcements/${notice}`).then((n) => { setSubject(n.title); setBody(channel === 'sms' ? `${n.title}: ${n.body}` : n.body) })
  }, [notice, channel])
  const audience = useMemo(() => ({ places, groups, departments, stages, members: people.map((p) => p.id), ...(gender ? { gender } : {}),
    ...(ageMin ? { age_min: Number(ageMin) } : {}), ...(ageMax ? { age_max: Number(ageMax) } : {}), ...(absent ? { absent_weeks: Number(absent) } : {}) }),
    [places, groups, departments, stages, people, gender, ageMin, ageMax, absent])
  const payload = { unit_id: unit, channel, subject, body, audience }
  const key = JSON.stringify(payload)
  useEffect(() => {
    if (!unit) return
    const t = setTimeout(() => { void post<Preview>('/api/messages/preview', JSON.parse(key)).then(setPreview).catch(() => setPreview(null)) }, 400)
    return () => clearTimeout(t)
  }, [key, unit])

  if (error) return <div className={ui.page}><ErrorBar error={error} /></div>
  if (!o) return <Loading />
  const templates = o.templates.filter((t) => t.channel === channel)
  const notReady = channel === 'sms' ? !o.sms.ready : !o.email.ready
  const max = channel === 'sms' ? o.sms.max : o.email.max
  const provider = o.sms.provider ?? 'the church\'s SMS provider'
  const smsIntro = o.sms.sender ? `Sent through ${provider}, from "${o.sms.sender}".` : `Sent through ${provider}.`
  const send = async () => {
    setBusy(true)
    setError(null)
    try {
      const r = await post<{ id: string }>('/api/messages', { ...payload, send_at: later ? new Date(sendAt).toISOString() : null })
      go(`/messages/${r.id}`)
    } catch (e) {
      setError(e)
      setBusy(false)
    }
  }

  return (
    <div className={ui.page}>
      <PageHeader title={channel === 'sms' ? 'New SMS' : 'New e-mail'}
        intro={channel === 'sms' ? smsIntro : 'Sent from the church\'s e-mail address, with a link to stop e-mails at the foot.'}
        actions={<Button onClick={() => go(channel === 'sms' ? '/messages/new?channel=email' : '/messages/new?channel=sms')}>{channel === 'sms' ? 'Write an e-mail instead' : 'Write an SMS instead'}</Button>} />
      {notReady && (
        <MessageBar intent="warning"><MessageBarBody>
          {channel === 'sms'
            ? <>SMS is not set up yet. {o.can_set_up ? <a href="/app/message-settings" onClick={(e) => { e.preventDefault(); go('/message-settings') }}>Choose the SMS provider</a> : 'Ask whoever keeps the church\'s details to choose the SMS provider.'}</>
            : 'E-mail is not set up on this server: e-mails are only written to its log. Whoever runs the server fills in the mail settings.'}
        </MessageBarBody></MessageBar>
      )}

      <Card title="Who it is for">
        <div className={ui.form}>
          {o.places.length > 1 && (
            <Field label="Members of" hint="Only members there (and at the places under it) can get it.">
              <Select value={unit} onChange={(_, d) => setUnit(d.value)}>{o.places.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</Select>
            </Field>
          )}
          <Pick label="Places" hint="Everyone there and at the places under it." options={o.places.filter((p) => p.id !== unit)} value={places} onChange={setPlaces} />
          <Pick label="Groups" options={o.groups.map((g) => ({ id: g.id, name: g.unit ? `${g.name} (${g.unit})` : g.name }))} value={groups} onChange={setGroups} />
          <Pick label="Ministries" options={o.departments} value={departments} onChange={setDepartments} />
          <People value={people} onChange={setPeople} />
          <p className={ui.muted} style={{ margin: 0 }}>
            {places.length + groups.length + departments.length + people.length === 0 ? 'Nobody chosen above: everyone the message can reach.' : 'Anyone in any of those.'}
          </p>
          <Pick label="Only these stages" placeholder="Any stage" options={o.stages} value={stages} onChange={setStages} />
          <Field label="Only">
            <Select value={gender} onChange={(_, d) => setGender(d.value)}>
              <option value="">Women and men</option><option value="female">Women</option><option value="male">Men</option>
            </Select>
          </Field>
          <div className={ui.row}>
            <Field label="Aged from" hint="Members with no date of birth are left out when an age is given.">
              <Input type="number" min={0} max={120} value={ageMin} onChange={(_, d) => setAgeMin(d.value)} style={{ maxWidth: '7rem' }} />
            </Field>
            <Field label="to"><Input type="number" min={0} max={120} value={ageMax} onChange={(_, d) => setAgeMax(d.value)} style={{ maxWidth: '7rem' }} /></Field>
          </div>
          <Field label="Only those not seen at a service for">
            <Select value={absent} onChange={(_, d) => setAbsent(d.value)}>
              <option value="">Anyone</option>
              {[2, 4, 8, 12, 26].map((w) => <option key={w} value={String(w)}>{w} weeks or more</option>)}
            </Select>
          </Field>
        </div>
      </Card>

      <Card title="The message">
        <div className={ui.form}>
          {templates.length > 0 && (
            <Field label="Start from a saved wording">
              <Select value="" onChange={(_, d) => { const t = templates.find((x) => x.id === d.value); if (t) { setBody(t.body); setSubject(t.subject ?? '') } }}>
                <option value="">Choose…</option>
                {templates.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
              </Select>
            </Field>
          )}
          {channel === 'email' && <Field label="Subject" required><Input value={subject} onChange={(_, d) => setSubject(d.value)} maxLength={150} /></Field>}
          <Field label="Message" required
            hint={channel === 'sms' && preview ? `${body.length} of ${max} characters · ${preview.measure.parts} SMS each${preview.measure.plain ? '' : ' (special letters make each SMS shorter)'}` : undefined}>
            <Textarea value={body} onChange={(_, d) => setBody(d.value)} rows={channel === 'sms' ? 5 : 12} maxLength={max} resize="vertical" />
          </Field>
          <div className={ui.row}>
            <span className={ui.muted}>Put in for each person:</span>
            {Object.entries(o.placeholders).map(([token, label]) => (
              <Button key={token} size="small" onClick={() => setBody((b) => `${b}${b && !b.endsWith(' ') ? ' ' : ''}${token}`)}>{label}</Button>
            ))}
          </div>
        </div>
      </Card>

      <Card title="When and who gets it">
        <div className={ui.form}>
          <RadioGroup value={later ? 'later' : 'now'} onChange={(_, d) => setLater(d.value === 'later')} layout="horizontal">
            <Radio value="now" label="Send now" /><Radio value="later" label="Send at" />
          </RadioGroup>
          {later && <Field label="Day and time"><Input type="datetime-local" value={sendAt} onChange={(_, d) => setSendAt(d.value)} /></Field>}
          {preview && (
            <div>
              <p style={{ margin: 0 }}>
                <strong>{preview.will_get === 1 ? '1 person gets it' : `${preview.will_get} people get it`}</strong>
                {channel === 'sms' && preview.parts > 0 && <> · about {preview.parts} SMS of credit</>}
                {later && <span className={ui.muted}> (worked out again when it goes)</span>}
              </p>
              {preview.sample.length > 0 && <p className={ui.muted} style={{ margin: 0 }}>{preview.sample.join(', ')}{preview.will_get > preview.sample.length ? '…' : ''}</p>}
              {Object.entries(preview.skipped).map(([why, n]) => <div key={why} className={ui.muted}>{n} not: {o.skipped[why] ?? why}</div>)}
            </div>
          )}
          <ErrorBar error={error} />
          <div className={ui.row}>
            <Button appearance="primary" disabledFocusable={busy || !body.trim() || notReady && channel === 'sms' || !preview?.will_get} onClick={() => void send()}>
              {busy ? 'Working…' : later ? 'Schedule it' : 'Send it'}
            </Button>
            <Button onClick={() => go('/messages')}>Cancel</Button>
          </div>
        </div>
      </Card>
    </div>
  )
}

function Pick({ label, hint, placeholder, options, value, onChange }: {
  label: string; hint?: string; placeholder?: string; options: Named[]; value: string[]; onChange: (v: string[]) => void
}) {
  if (options.length === 0) return null
  const chosen = options.filter((x) => value.includes(x.id)).map((x) => x.name).join(', ')
  return (
    <Field label={label} hint={hint}>
      <Dropdown multiselect placeholder={placeholder ?? 'None'} value={chosen} selectedOptions={value} onOptionSelect={(_, d) => onChange(d.selectedOptions)}>
        {options.map((x) => <Option key={x.id} value={x.id}>{x.name}</Option>)}
      </Dropdown>
    </Field>
  )
}

/** Chosen people, found by name, number or phone among the members the person may message. */
function People({ value, onChange }: { value: Named[]; onChange: (v: Named[]) => void }) {
  const ui = useUi()
  const [q, setQ] = useState('')
  const [found, setFound] = useState<Person[]>([])
  useEffect(() => {
    if (q.trim().length < 2) { setFound([]); return }
    const t = setTimeout(() => { void get<{ rows: Person[] }>(`/api/messages/people?q=${encodeURIComponent(q.trim())}`).then((r) => setFound(r.rows)).catch(() => setFound([])) }, 250)
    return () => clearTimeout(t)
  }, [q])
  return (
    <>
      <Field label="People">
        <Input contentBefore={<SearchRegular />} value={q} onChange={(_, d) => setQ(d.value)} placeholder="Name, number or phone" />
      </Field>
      {found.filter((p) => !value.some((v) => v.id === p.id)).slice(0, 8).map((p) => (
        <div key={p.id} className={ui.row}>
          <Button size="small" onClick={() => { onChange([...value, { id: p.id, name: p.name }]); setQ('') }}>Add</Button>
          <span>{p.name} <span className={ui.muted}>· {p.number} · {p.unit}{!p.phone && ' · no phone'}{!p.email && ' · no e-mail'}</span></span>
        </div>
      ))}
      {value.length > 0 && (
        <div className={ui.row}>
          {value.map((p) => (
            <Button key={p.id} size="small" appearance="outline" icon={<DismissRegular />} iconPosition="after" aria-label={`Take ${p.name} off`}
              onClick={() => onChange(value.filter((v) => v.id !== p.id))}>{p.name}</Button>
          ))}
        </div>
      )}
    </>
  )
}
