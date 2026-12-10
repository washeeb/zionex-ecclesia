import { Badge, Button, Dialog, DialogActions, DialogBody, DialogContent, DialogSurface, DialogTitle, Input, MessageBar, MessageBarBody } from '@fluentui/react-components'
import { CameraRegular, PersonStarRegular, QrCodeRegular, SearchRegular } from '@fluentui/react-icons'
import { Card } from '@washeeb/zionex-office-ui'
import { useCallback, useEffect, useRef, useState } from 'react'
import { get, post } from '../../api'
import { ErrorBar, Loading, PageHeader, useUi } from '../../components/ui'
import { go } from '../../router'
import { useSession } from '../../session'
import type { MemberChoices, MemberFull, Person, ServiceFull } from '../../types'
import { AddMember } from '../members/AddMember'
import { ServicePicker, useDeskService, when } from './ServicePicker'

type Result = { name: string; already: boolean; at: string }
type Detector = { detect: (v: HTMLVideoElement) => Promise<{ rawValue: string }[]> }
const time = (iso: string) => new Date(iso).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' })

/**
 * The check-in desk: scan member cards (a USB or Bluetooth scanner types into the box; a phone or tablet can use its
 * camera), or find people by name. Checking someone in twice is harmless.
 */
export function CheckInPage() {
  const ui = useUi()
  const { can } = useSession()
  const [serviceId, setServiceId] = useDeskService()
  const [service, setService] = useState<ServiceFull | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [result, setResult] = useState<Result | null>(null)
  const [scan, setScan] = useState('')
  const [typed, setTyped] = useState('')
  const [people, setPeople] = useState<Person[]>([])
  const [camera, setCamera] = useState(false)
  const [adding, setAdding] = useState<MemberChoices | null>(null)
  const scanBox = useRef<HTMLInputElement>(null)

  const load = useCallback(async () => {
    if (!serviceId) return
    try {
      const s = await get<ServiceFull>(`/api/services/${serviceId}`)
      if (s.status !== 'open') { setServiceId(null); return }
      setService(s)
    } catch (e) { setServiceId(null); setError(e) }
  }, [serviceId, setServiceId])
  useEffect(() => { setService(null); void load() }, [load])
  useEffect(() => {
    const q = typed.trim()
    if (!serviceId || q.length < 2) { setPeople([]); return }
    const t = setTimeout(() => { void get<Person[]>(`/api/services/${serviceId}/people?q=${encodeURIComponent(q)}`).then(setPeople).catch(setError) }, 300)
    return () => clearTimeout(t)
  }, [typed, serviceId])

  const checkIn = async (body: { card?: string; member_id?: string }) => {
    setError(null)
    try {
      const r = await post<{ already: boolean; at: string; member: { id: string; name: string } }>(`/api/services/${serviceId}/check-in`, body)
      setResult({ name: r.member.name, already: r.already, at: r.at })
      setPeople((p) => p.map((x) => (x.id === r.member.id ? { ...x, checked_in: true } : x)))
      void load()
    } catch (e) { setResult(null); setError(e) }
    scanBox.current?.focus()
  }

  if (!serviceId) {
    return (
      <div className={ui.page}>
        <PageHeader title="Check-in" intro="Check people in as they arrive: scan their member card, or find them by name." />
        <ErrorBar error={error} />
        <ServicePicker onPick={setServiceId} />
      </div>
    )
  }
  if (!service) return error ? <ErrorBar error={error} /> : <Loading />
  const live = service.attendees.filter((a) => !a.removed)

  return (
    <div className={ui.page}>
      <PageHeader title={`Check-in: ${service.name}`} intro={`${service.unit.name} · ${when(service)} · ${service.checked_in} checked in`}
        actions={(
          <div className={ui.row}>
            {can('members.manage') && <Button icon={<PersonStarRegular />} onClick={() => void get<MemberChoices>('/api/members/choices').then(setAdding).catch(setError)}>
              Add first-timer</Button>}
            <Button onClick={() => go(`/services/${service.id}`)}>Service page</Button>
            <Button appearance="subtle" onClick={() => setServiceId(null)}>Another service</Button>
          </div>
        )} />
      <ErrorBar error={error} />
      {result && (
        <MessageBar intent={result.already ? 'info' : 'success'}>
          <MessageBarBody><strong>{result.name}</strong> {result.already ? `was already checked in at ${time(result.at)}.` : 'is checked in.'}</MessageBarBody>
        </MessageBar>
      )}

      <Card title="Scan a member card">
        <form className={ui.row} onSubmit={(e) => { e.preventDefault(); const v = scan.trim(); setScan(''); if (v) void checkIn({ card: v }) }}>
          <Input ref={scanBox} autoFocus value={scan} onChange={(_, d) => setScan(d.value)} contentBefore={<QrCodeRegular />} aria-label="Scan a member card"
            placeholder="Scan here (the scanner types the card's code)" style={{ minWidth: 0, width: 'min(420px, 100%)' }} />
          {'BarcodeDetector' in window && <Button icon={<CameraRegular />} onClick={() => setCamera(true)}>Use the camera</Button>}
        </form>
      </Card>

      <Card title="Find by name">
        <div className={ui.form}>
          <Input value={typed} onChange={(_, d) => setTyped(d.value)} contentBefore={<SearchRegular />} aria-label="Find by name, number or phone"
            placeholder="Name, member number or phone" style={{ minWidth: 0, width: 'min(420px, 100%)' }} />
          {typed.trim().length >= 2 && people.length === 0 && <p className={ui.muted}>Nobody found. Check the spelling, or add them as a first-timer.</p>}
          {people.map((p) => (
            <div key={p.id} className={ui.row} style={{ justifyContent: 'space-between' }}>
              <div><strong>{p.name}</strong> <span className={ui.muted}>· {p.reference} · {p.unit}{p.household ? ` · ${p.household}` : ''}{p.phone ? ` · ${p.phone}` : ''}</span></div>
              {p.checked_in ? <Badge color="success">In</Badge> : <Button appearance="primary" onClick={() => void checkIn({ member_id: p.id })}>Check in</Button>}
            </div>
          ))}
        </div>
      </Card>

      <Card title={`Checked in (${live.length})`}>
        {live.length === 0 && <p className={ui.muted}>Nobody yet.</p>}
        {live.slice(0, 15).map((a) => (
          <div key={a.id}>{a.member.name} <span className={ui.muted}>· {time(a.at)}{a.member.first_visit ? ' · first visit' : ''}</span></div>
        ))}
        {live.length > 15 && <p className={ui.muted}>and {live.length - 15} more on the service page.</p>}
      </Card>

      {camera && <CameraScan onClose={() => setCamera(false)} onCode={(code) => { setCamera(false); void checkIn({ card: code }) }} />}
      {adding && <AddMember kind="visitor" choices={adding} unitId={service.unit.id} onClose={() => setAdding(null)}
        onAdded={async (m: MemberFull) => { setAdding(null); await checkIn({ member_id: m.id }) }} />}
    </div>
  )
}

/** The device's camera reads the QR code (browsers with a barcode detector: Chrome and Edge on Android, Windows, macOS). */
function CameraScan({ onClose, onCode }: { onClose: () => void; onCode: (code: string) => void }) {
  const video = useRef<HTMLVideoElement>(null)
  const [error, setError] = useState('')
  // The camera opens once: a new onCode from the page (it re-renders) must not restart it.
  const told = useRef(onCode)
  told.current = onCode
  useEffect(() => {
    let stream: MediaStream | null = null
    let timer = 0
    let stopped = false
    const Ctor = (window as unknown as { BarcodeDetector: new (o: object) => Detector }).BarcodeDetector
    const detector = new Ctor({ formats: ['qr_code'] })
    void navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } }).then(async (s) => {
      stream = s
      if (stopped || !video.current) return
      video.current.srcObject = s
      await video.current.play()
      const look = async () => {
        if (stopped || !video.current) return
        const found = await detector.detect(video.current).catch(() => [])
        if (found[0]?.rawValue) told.current(found[0].rawValue)
        else timer = window.setTimeout(() => void look(), 250)
      }
      void look()
    }).catch(() => setError('The camera could not be opened. Allow the camera for this site, or use a scanner.'))
    return () => { stopped = true; window.clearTimeout(timer); stream?.getTracks().forEach((t) => t.stop()) }
  }, [])
  return (
    <Dialog open onOpenChange={(_, d) => !d.open && onClose()}>
      <DialogSurface>
        <DialogBody>
          <DialogTitle>Hold the card up to the camera</DialogTitle>
          <DialogContent>
            {error ? <ErrorBar error={error} /> : <video ref={video} muted playsInline style={{ width: '100%', borderRadius: 8, background: '#000' }} />}
          </DialogContent>
          <DialogActions><Button onClick={onClose}>Close</Button></DialogActions>
        </DialogBody>
      </DialogSurface>
    </Dialog>
  )
}
