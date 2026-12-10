import {
  Badge, Button, Checkbox, Field, Input, MessageBar, MessageBarBody, Radio, RadioGroup, Select, Tab, TabList, Textarea, makeStyles, tokens,
} from '@fluentui/react-components'
import { PrintRegular, SearchRegular, WarningRegular } from '@fluentui/react-icons'
import { Card } from '@washeeb/zionex-office-ui'
import { useCallback, useEffect, useState } from 'react'
import { get, post } from '../../api'
import { ChildLabels, PrintSheet } from '../../components/Print'
import { ErrorBar, FormDialog, Loading, PageHeader, useUi } from '../../components/ui'
import type { ChildIn, FamilyChild, Labels, Room, ServiceFull } from '../../types'
import { ServicePicker, useDeskService, when } from './ServicePicker'

const useStyles = makeStyles({
  code: { fontSize: '56px', fontWeight: tokens.fontWeightBold, letterSpacing: '8px', lineHeight: 1.1, fontFamily: tokens.fontFamilyMonospace },
  photo: { width: '96px', height: '112px', objectFit: 'cover', borderRadius: tokens.borderRadiusMedium, border: `1px solid ${tokens.colorNeutralStroke2}` },
  noPhoto: { width: '96px', height: '112px', borderRadius: tokens.borderRadiusMedium, border: `1px dashed ${tokens.colorNeutralStroke2}`,
    display: 'grid', placeItems: 'center', color: tokens.colorNeutralForeground3, fontSize: tokens.fontSizeBase200, textAlign: 'center' },
  people: { display: 'flex', gap: tokens.spacingHorizontalL, flexWrap: 'wrap', alignItems: 'flex-start' },
})

type Done = { code: string; emailed_to: string | null; email_error: string | null; labels: Labels }
const time = (iso: string) => new Date(iso).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' })

/**
 * Children's check-in: a parent checks their children into rooms and gets one pick-up code (labels, the screen, and
 * e-mail when asked). At pick-up the code is entered and the staff compare the person collecting with the photos of
 * those allowed to collect the child. Releasing a child without the code, or to someone not on the list, needs a reason.
 */
export function ChildrenPage() {
  const ui = useUi()
  const [serviceId, setServiceId] = useDeskService()
  const [service, setService] = useState<ServiceFull | null>(null)
  const [rooms, setRooms] = useState<Room[]>([])
  const [tab, setTab] = useState<'in' | 'pickup' | 'still'>('in')
  const [error, setError] = useState<unknown>(null)
  const load = useCallback(async () => {
    if (!serviceId) return
    try {
      const s = await get<ServiceFull>(`/api/services/${serviceId}`)
      if (!s.has_children || s.status !== 'open') { setServiceId(null); return }
      setService(s)
      setRooms((await get<Room[]>(`/api/child-rooms?unit_id=${s.unit.id}`)).filter((r) => r.is_active))
    } catch (e) { setServiceId(null); setError(e) }
  }, [serviceId, setServiceId])
  useEffect(() => { setService(null); void load() }, [load])

  if (!serviceId) {
    return (
      <div className={ui.page}>
        <PageHeader title="Children's check-in" intro="Check children into their rooms with a pick-up code, and hand them back only to those allowed to collect them." />
        <ErrorBar error={error} />
        <ServicePicker children onPick={setServiceId} />
      </div>
    )
  }
  if (!service) return error ? <ErrorBar error={error} /> : <Loading />
  const still = service.children_in.filter((c) => c.status === 'in')

  return (
    <div className={ui.page}>
      <PageHeader title={`Children: ${service.name}`} intro={`${service.unit.name} · ${when(service)} · ${still.length} in the rooms now`}
        actions={<Button appearance="subtle" onClick={() => setServiceId(null)}>Another service</Button>} />
      <ErrorBar error={error} />
      {rooms.length === 0 && <MessageBar intent="warning"><MessageBarBody>{service.unit.name} has no children's rooms yet. Add them under Service times & rooms.</MessageBarBody></MessageBar>}
      <TabList selectedValue={tab} onTabSelect={(_, d) => setTab(d.value as typeof tab)}>
        <Tab value="in">Check in</Tab>
        <Tab value="pickup">Pick up</Tab>
        <Tab value="still">Still in ({still.length})</Tab>
      </TabList>
      {tab === 'in' && <CheckInChildren service={service} rooms={rooms} onDone={load} />}
      {tab === 'pickup' && <PickUp service={service} onDone={load} />}
      {tab === 'still' && <StillIn serviceId={service.id} rows={service.children_in} onDone={load} />}
    </div>
  )
}

function CheckInChildren({ service, rooms, onDone }: { service: ServiceFull; rooms: Room[]; onDone: () => Promise<void> }) {
  const ui = useUi()
  const s = useStyles()
  const [typed, setTyped] = useState('')
  const [found, setFound] = useState<FamilyChild[]>([])
  const [picked, setPicked] = useState<Record<string, string>>({}) // child id => room id
  const [broughtChoice, setBrought] = useState<string | null>(null) // member id, '' for someone else, null: the first adult
  const [broughtName, setBroughtName] = useState('')
  const [email, setEmail] = useState(true)
  const [error, setError] = useState<unknown>(null)
  const [busy, setBusy] = useState(false)
  const [done, setDone] = useState<Done | null>(null)
  const [printing, setPrinting] = useState(false)

  useEffect(() => {
    const q = typed.trim()
    if (q.length < 2) { setFound([]); return }
    const t = setTimeout(() => { void get<FamilyChild[]>(`/api/services/${service.id}/families?q=${encodeURIComponent(q)}`).then(setFound).catch(setError) }, 300)
    return () => clearTimeout(t)
  }, [typed, service.id])

  const chosen = found.filter((c) => picked[c.id] !== undefined)
  const adults = [...new Map(chosen.flatMap((c) => c.adults).map((a) => [a.id, a])).values()]
  const brought = broughtChoice === '' ? '' : broughtChoice && adults.some((a) => a.id === broughtChoice) ? broughtChoice : (adults[0]?.id ?? '')
  const canEmail = adults.find((a) => a.id === brought)?.email ?? false
  const toggle = (c: FamilyChild, on: boolean) => setPicked((p) => {
    const n = { ...p }
    if (on) n[c.id] = c.suggested_room ?? (rooms.length === 1 ? rooms[0].id : '')
    else delete n[c.id]
    return n
  })

  const submit = async () => {
    setError(null)
    setBusy(true)
    try {
      const r = await post<Done>(`/api/services/${service.id}/children`, {
        children: chosen.map((c) => ({ member_id: c.id, room_id: picked[c.id] })), brought_by_member_id: brought || null,
        brought_by_name: brought ? null : broughtName, email_code: brought !== '' && canEmail && email,
      })
      setDone(r)
      setPrinting(true)
      await onDone()
    } catch (e) { setError(e) } finally { setBusy(false) }
  }
  const reset = () => { setDone(null); setPicked({}); setTyped(''); setFound([]); setBrought(null); setBroughtName('') }

  if (done) {
    return (
      <Card title="Checked in">
        <div className={ui.form}>
          <div>Pick-up code</div>
          <div className={s.code} aria-label={`Pick-up code ${done.code.split('').join(' ')}`}>{done.code}</div>
          <div>{done.labels.children.map((c) => `${c.name} (${c.room})`).join(', ')}</div>
          {done.emailed_to && <MessageBar intent="success"><MessageBarBody>The code was e-mailed to {done.emailed_to}.</MessageBarBody></MessageBar>}
          {done.email_error && <MessageBar intent="warning"><MessageBarBody>{done.email_error}</MessageBarBody></MessageBar>}
          <div className={ui.row}>
            <Button icon={<PrintRegular />} onClick={() => setPrinting(true)}>Print the labels again</Button>
            <Button appearance="primary" onClick={reset}>Next family</Button>
          </div>
        </div>
        {printing && <PrintSheet onDone={() => setPrinting(false)}><ChildLabels labels={done.labels} /></PrintSheet>}
      </Card>
    )
  }

  return (
    <Card title="Find the family">
      <div className={ui.form}>
        <ErrorBar error={error} />
        <Input value={typed} onChange={(_, d) => setTyped(d.value)} contentBefore={<SearchRegular />} aria-label="Child's or parent's name, number or phone"
          placeholder="Child's or parent's name, or the parent's phone" style={{ minWidth: 0, width: 'min(420px, 100%)' }} />
        {typed.trim().length >= 2 && found.length === 0 && (
          <p className={ui.muted}>No child found. A child is someone under 18 (by date of birth) or a child in a household. Add them under Members first.</p>
        )}
        {found.map((c) => (
          <div key={c.id} className={ui.row} style={{ justifyContent: 'space-between' }}>
            <Checkbox disabled={c.checked_in} checked={picked[c.id] !== undefined} onChange={(_, d) => toggle(c, !!d.checked)}
              label={<span><strong>{c.name}</strong> <span className={ui.muted}>· {c.age !== null ? `${c.age} yrs` : 'age not known'}{c.household ? ` · ${c.household}` : ''}</span>
                {c.allergies && <> <Badge color="danger" icon={<WarningRegular />}>Allergies: {c.allergies}</Badge></>}
                {c.checked_in && <> <Badge color="success">Already in</Badge></>}</span>} />
            {picked[c.id] !== undefined && (
              <Select aria-label={`Room for ${c.first_name}`} value={picked[c.id]} onChange={(_, d) => setPicked({ ...picked, [c.id]: d.value })}>
                <option value="">Room…</option>
                {rooms.map((r) => <option key={r.id} value={r.id}>{r.name}{r.min_age !== null || r.max_age !== null ? ` (${r.min_age ?? 0}–${r.max_age ?? 18})` : ''}</option>)}
              </Select>
            )}
          </div>
        ))}
        {chosen.length > 0 && (
          <>
            {chosen.filter((c) => c.care_notes).map((c) => <MessageBar key={c.id} intent="info"><MessageBarBody><strong>{c.first_name}:</strong> {c.care_notes}</MessageBarBody></MessageBar>)}
            <Field label="Brought by (gets the parent's tag)" required>
              <RadioGroup value={brought} onChange={(_, d) => setBrought(d.value)}>
                {adults.map((a) => <Radio key={a.id} value={a.id} label={a.name} />)}
                <Radio value="" label="Someone else" />
              </RadioGroup>
            </Field>
            {brought === '' && <Field label="Their name" required><Input value={broughtName} onChange={(_, d) => setBroughtName(d.value)} /></Field>}
            {brought !== '' && <Checkbox checked={canEmail && email} disabled={!canEmail} onChange={(_, d) => setEmail(!!d.checked)}
              label={canEmail ? 'E-mail them the pick-up code' : 'No e-mail address on their record: the code is on the tag and the screen'} />}
            <div><Button appearance="primary" disabledFocusable={busy || chosen.some((c) => !picked[c.id])} onClick={() => void submit()}>
              {busy ? 'Working…' : `Check in ${chosen.length === 1 ? chosen[0].first_name : `${chosen.length} children`}`}</Button></div>
          </>
        )}
      </div>
    </Card>
  )
}

function PickUp({ service, onDone }: { service: ServiceFull; onDone: () => Promise<void> }) {
  const ui = useUi()
  const [code, setCode] = useState('')
  const [found, setFound] = useState<ChildIn[] | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [collecting, setCollecting] = useState<ChildIn | null>(null)
  const look = async () => {
    setError(null)
    setFound(null)
    try { setFound(await get<ChildIn[]>(`/api/services/${service.id}/pickup?code=${encodeURIComponent(code.trim())}`)) } catch (e) { setError(e) }
  }
  return (
    <Card title="Pick up">
      <div className={ui.form}>
        <form className={ui.row} onSubmit={(e) => { e.preventDefault(); void look() }}>
          <Input value={code} onChange={(_, d) => setCode(d.value.toUpperCase())} aria-label="Pick-up code" placeholder="Code on the parent's tag" maxLength={8}
            style={{ width: '200px', fontFamily: 'monospace', letterSpacing: '3px' }} autoFocus />
          <Button type="submit" appearance="primary" disabled={code.trim().length < 4}>Find</Button>
        </form>
        <ErrorBar error={error} />
        {found?.map((c) => (
          <div key={c.id} className={ui.row} style={{ justifyContent: 'space-between' }}>
            <div><strong>{c.child.name}</strong> <span className={ui.muted}>· {c.room} · in at {time(c.at)} · brought by {c.brought_by}</span></div>
            <Button appearance="primary" onClick={() => setCollecting(c)}>Hand over…</Button>
          </div>
        ))}
        <p className={ui.muted}>No tag? Find the child under Still in and release them with a reason.</p>
      </div>
      {collecting && <CollectDialog checkin={collecting} code={code.trim()} onClose={() => setCollecting(null)}
        onDone={async () => { setFound((f) => f?.filter((x) => x.id !== collecting.id) ?? null); await onDone() }} />}
    </Card>
  )
}

function StillIn({ serviceId, rows, onDone }: { serviceId: string; rows: ChildIn[]; onDone: () => Promise<void> }) {
  const ui = useUi()
  const [releasing, setReleasing] = useState<ChildIn | null>(null)
  const [full, setFull] = useState<ChildIn | null>(null)
  const still = rows.filter((c) => c.status === 'in')
  const gone = rows.filter((c) => c.status === 'collected')
  // The dialog needs the list of who may collect the child: the pick-up lookup carries it; here it is fetched.
  const open = async (c: ChildIn) => { setReleasing(c); setFull(null); const all = await get<ChildIn[]>(`/api/children/still-in?service_id=${serviceId}`); setFull(all.find((x) => x.id === c.id) ?? c) }
  return (
    <Card title="Still in the rooms">
      {still.length === 0 && <p className={ui.muted}>Every child has been collected.</p>}
      {still.map((c) => (
        <div key={c.id} className={ui.row} style={{ justifyContent: 'space-between' }}>
          <div><strong>{c.child.name}</strong> <span className={ui.muted}>· {c.room} · in at {time(c.at)} · brought by {c.brought_by}</span>
            {c.child.allergies && <> <Badge color="danger">Allergies: {c.child.allergies}</Badge></>}
            {c.wrong_codes > 0 && <> <Badge color="warning">{c.wrong_codes} wrong code{c.wrong_codes > 1 ? 's' : ''}</Badge></>}</div>
          <Button onClick={() => void open(c)}>Release…</Button>
        </div>
      ))}
      {gone.length > 0 && <h3>Collected</h3>}
      {gone.map((c) => (
        <div key={c.id} className={ui.muted}>{c.child.name} · {c.room} · collected at {c.collected_at ? time(c.collected_at) : ''} by {c.collected_by_name ?? 'someone'}
          {c.code_matched === false ? ' · without the code' : ''}</div>
      ))}
      {releasing && full && <CollectDialog checkin={full} code="" onClose={() => setReleasing(null)} onDone={onDone} />}
    </Card>
  )
}

/** The photo check: the child, then everyone who may collect them, with photos; choose who is collecting. */
function CollectDialog({ checkin, code, onClose, onDone }: { checkin: ChildIn; code: string; onClose: () => void; onDone: () => Promise<void> }) {
  const ui = useUi()
  const s = useStyles()
  const [who, setWho] = useState(checkin.collectors?.[0]?.id ?? 'brought')
  const [other, setOther] = useState('')
  const [reason, setReason] = useState('')
  const needsReason = code === '' || who === 'other'
  const face = (src: string | null, name: string) => (src ? <img className={s.photo} src={src} alt={`Photo of ${name}`} /> : <div className={s.noPhoto}>No photo</div>)
  return (
    <FormDialog open title={`Hand over ${checkin.child.first_name}`} submit="Hand over" onClose={onClose}
      onSubmit={async () => {
        await post(`/api/child-checkins/${checkin.id}/collect`, { code: code || null, collector: who === 'other' ? null : who, other_name: who === 'other' ? other : null,
          reason: needsReason ? reason : null })
        await onDone()
      }}>
      <div className={s.people}>
        <div>{face(checkin.child.photo, checkin.child.name)}<div><strong>{checkin.child.name}</strong></div><div className={ui.muted}>{checkin.room}</div></div>
      </div>
      {checkin.child.care_notes && <MessageBar intent="info"><MessageBarBody>{checkin.child.care_notes}</MessageBarBody></MessageBar>}
      <Field label="Who is collecting? Compare them with the photo." required>
        <RadioGroup value={who} onChange={(_, d) => setWho(d.value)}>
          <div className={s.people}>
            {(checkin.collectors ?? []).map((c) => (
              <div key={c.id}>{face(c.photo, c.name)}<Radio value={c.id} label={`${c.name} (${c.relationship})`} /></div>
            ))}
            <div>{face(checkin.brought_by_photo, checkin.brought_by ?? '')}<Radio value="brought" label={`${checkin.brought_by ?? 'Who brought them'} (brought them)`} /></div>
          </div>
          <Radio value="other" label="Someone not on the list" />
        </RadioGroup>
      </Field>
      {who === 'other' && <Field label="Their name" required><Input value={other} onChange={(_, d) => setOther(d.value)} /></Field>}
      {needsReason && (
        <Field label="Reason (kept in the audit trail)" required hint={code === '' ? 'There is no code: say why the child is released anyway.' : 'They are not on the list.'}>
          <Textarea value={reason} onChange={(_, d) => setReason(d.value)} />
        </Field>
      )}
    </FormDialog>
  )
}
