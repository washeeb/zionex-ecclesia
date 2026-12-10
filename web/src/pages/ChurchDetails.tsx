import { Button, Field, Input, Switch } from '@fluentui/react-components'
import { useEffect, useRef, useState } from 'react'
import { del, get, patch, post } from '../api'
import { ErrorBar, Loading, PageHeader, useUi } from '../components/ui'
import { useSession } from '../session'
import type { Church } from '../types'

/** The church's details, levels in use and logo. Used on its own page and inside the set-up wizard. */
export function ChurchDetailsForm({ onSaved }: { onSaved?: () => void }) {
  const ui = useUi()
  const { refresh } = useSession()
  const [church, setChurch] = useState<Church | null>(null)
  const [error, setError] = useState<unknown>(null)
  const [saved, setSaved] = useState(false)
  const [logoKey, setLogoKey] = useState(0)
  const file = useRef<HTMLInputElement>(null)
  useEffect(() => { void get<Church>('/api/church').then(setChurch).catch(setError) }, [])
  if (!church) return error ? <ErrorBar error={error} /> : <Loading />
  const set = (k: keyof Church, v: unknown) => { setSaved(false); setChurch({ ...church, [k]: v }) }

  const save = async () => {
    setError(null)
    try {
      setChurch(await patch<Church>('/api/church', {
        name: church.name, short_name: church.short_name || null, code: church.code, address: church.address || null, phone: church.phone || null,
        email: church.email || null, website: church.website || null, currency: church.currency, timezone: church.timezone,
        uses_areas: church.uses_areas, uses_districts: church.uses_districts,
      }))
      setSaved(true)
      await refresh()
      onSaved?.()
    } catch (e) { setError(e) }
  }
  const upload = async (f: File) => {
    setError(null)
    const form = new FormData()
    form.append('logo', f)
    try {
      setChurch(await post<Church>('/api/church/logo', form))
      setLogoKey((k) => k + 1)
      await refresh()
    } catch (e) { setError(e) }
  }

  return (
    <form className={ui.form} onSubmit={(e) => { e.preventDefault(); void save() }}>
      <ErrorBar error={error} />
      {saved && <p style={{ margin: 0 }}>Saved.</p>}
      <Field label="Church or denomination name" required><Input value={church.name} onChange={(_, d) => set('name', d.value)} /></Field>
      <Field label="Short name (shown in the top bar)"><Input value={church.short_name ?? ''} onChange={(_, d) => set('short_name', d.value)} /></Field>
      <Field label="Church code" required hint="2 to 8 letters or digits, such as COP. Every receipt, voucher and member number starts with it (COP-GR000001), so no two churches give the same number. Numbers already given keep the code they were given with.">
        <Input value={church.code} maxLength={8} onChange={(_, d) => set('code', d.value.toUpperCase().replace(/[^A-Z0-9]/g, ''))} />
      </Field>
      <Field label="Address"><Input value={church.address ?? ''} onChange={(_, d) => set('address', d.value)} /></Field>
      <div className={ui.row}>
        <Field label="Phone"><Input value={church.phone ?? ''} onChange={(_, d) => set('phone', d.value)} /></Field>
        <Field label="E-mail"><Input type="email" value={church.email ?? ''} onChange={(_, d) => set('email', d.value)} /></Field>
        <Field label="Website"><Input type="url" value={church.website ?? ''} onChange={(_, d) => set('website', d.value)} placeholder="https://" /></Field>
      </div>
      <div className={ui.row}>
        <Field label="Currency"><Input value={church.currency} maxLength={3} onChange={(_, d) => set('currency', d.value.toUpperCase())} /></Field>
        <Field label="Time zone"><Input value={church.timezone} onChange={(_, d) => set('timezone', d.value)} /></Field>
      </div>
      <Switch checked={church.uses_areas} onChange={(_, d) => set('uses_areas', d.checked)}
        label={`The church has ${church.levels.area.toLowerCase()}s (groups of districts)`} />
      <Switch checked={church.uses_districts} onChange={(_, d) => set('uses_districts', d.checked)}
        label={`The church has ${church.levels.district.toLowerCase()}s (groups of assemblies)`} />
      <div className={ui.row}>
        {church.has_logo && <img key={logoKey} src={`/api/church/logo?v=${logoKey}`} alt="Church logo" style={{ width: 64, height: 64, objectFit: 'contain' }} />}
        <input ref={file} type="file" accept="image/png,image/jpeg,image/webp" hidden onChange={(e) => e.target.files?.[0] && void upload(e.target.files[0])} />
        <Button onClick={() => file.current?.click()}>{church.has_logo ? 'Change the logo' : 'Add a logo'}</Button>
        {church.has_logo && <Button onClick={() => void del<Church>('/api/church/logo').then(setChurch).then(refresh).catch(setError)}>Remove the logo</Button>}
        <span className={ui.muted}>PNG, JPEG or WebP, up to 1 MB.</span>
      </div>
      <div><Button type="submit" appearance="primary">Save</Button></div>
    </form>
  )
}

export function ChurchDetailsPage() {
  const ui = useUi()
  return (
    <div className={ui.page}>
      <PageHeader title="Church details" intro="The name, contact details and logo shown on the sign-in page, receipts and messages." />
      <div className={ui.card}><ChurchDetailsForm /></div>
    </div>
  )
}
