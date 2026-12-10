import { Badge, Button, Checkbox, Field, Input, Select } from '@fluentui/react-components'
import { AddRegular } from '@fluentui/react-icons'
import { Card, useLoad } from '@washeeb/zionex-office-ui'
import { useEffect, useState } from 'react'
import { get, patch, post, put } from '../../api'
import { ErrorBar, FormDialog, Loading, PageHeader, ReasonDialog, useUi } from '../../components/ui'
import type { PrayerChainRow, PrayerOptions } from '../../types'

/** Prayer chains (intercessors) at the places where the person gives out care, and who is on each. */
export function PrayerChainsPage() {
  const ui = useUi()
  const [tick, setTick] = useState(0)
  const { data, loading, error } = useLoad(() => get<PrayerChainRow[]>('/api/prayer-chains'), [tick])
  const [dialog, setDialog] = useState<'new' | { members: PrayerChainRow } | { rename: PrayerChainRow } | { close: PrayerChainRow } | { reopen: PrayerChainRow } | null>(null)
  const reload = () => setTick((t) => t + 1)
  if (loading && !data) return <Loading />

  return (
    <div className={ui.page}>
      <PageHeader title="Prayer chains" intro="Teams that pray for the requests sent to them. Being on a chain is what lets someone read its requests; the bell tells them of new ones."
        actions={<Button appearance="primary" icon={<AddRegular />} onClick={() => setDialog('new')}>Add a chain</Button>} />
      <ErrorBar error={error} />
      {data?.length === 0 && <p className={ui.muted}>No prayer chains yet.</p>}
      {data?.map((c) => (
        <Card key={c.id} title={c.name}>
          <p className={ui.muted} style={{ marginTop: 0 }}>{c.unit}{!c.is_active && <> · <Badge appearance="tint">Closed</Badge></>}</p>
          <p>{c.members.length ? c.members.map((m) => m.name).join(', ') : 'Nobody on it yet.'}</p>
          <div className={ui.row}>
            {c.is_active && <Button size="small" onClick={() => setDialog({ members: c })}>Who is on it</Button>}
            <Button size="small" appearance="subtle" onClick={() => setDialog({ rename: c })}>Rename</Button>
            {c.is_active ? <Button size="small" appearance="subtle" onClick={() => setDialog({ close: c })}>Close</Button>
              : <Button size="small" appearance="subtle" onClick={() => setDialog({ reopen: c })}>Reopen</Button>}
          </div>
        </Card>
      ))}
      {dialog === 'new' && <NewChain onClose={() => setDialog(null)} onSaved={reload} />}
      {dialog && typeof dialog === 'object' && 'members' in dialog && <Members chain={dialog.members} onClose={() => setDialog(null)} onSaved={reload} />}
      {dialog && typeof dialog === 'object' && 'rename' in dialog && <Rename chain={dialog.rename} onClose={() => setDialog(null)} onSaved={reload} />}
      <ReasonDialog open={!!dialog && typeof dialog === 'object' && 'close' in dialog} title="Close the chain" what="No new requests can be sent to it, and its members no longer read its requests."
        submit="Close" onClose={() => setDialog(null)}
        onSubmit={async (reason) => { if (dialog && typeof dialog === 'object' && 'close' in dialog) { await post(`/api/prayer-chains/${dialog.close.id}/close`, { reason }); reload() } }} />
      <ReasonDialog open={!!dialog && typeof dialog === 'object' && 'reopen' in dialog} title="Reopen the chain" what="Its members read its requests again." submit="Reopen"
        onClose={() => setDialog(null)}
        onSubmit={async (reason) => { if (dialog && typeof dialog === 'object' && 'reopen' in dialog) { await post(`/api/prayer-chains/${dialog.reopen.id}/reopen`, { reason }); reload() } }} />
    </div>
  )
}

function NewChain({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const [places, setPlaces] = useState<{ id: string; name: string }[]>([])
  const [v, setV] = useState({ unit: '', name: '' })
  // The places where the person may give out care are where they may keep chains.
  useEffect(() => { void get<PrayerOptions>('/api/prayer-requests/options').then((o) => { const mine = o.places.filter((p) => p.manage); setPlaces(mine); setV((x) => ({ ...x, unit: mine[0]?.id ?? '' })) }) }, [])
  return (
    <FormDialog open title="Add a prayer chain" submit="Add" onClose={onClose}
      onSubmit={async () => { await post('/api/prayer-chains', { unit_id: v.unit, name: v.name }); onSaved() }}>
      <Field label="Place" required hint="Requests taken down here, or at any place under it, may be sent to the chain.">
        <Select value={v.unit} onChange={(_, x) => setV({ ...v, unit: x.value })}>{places.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</Select>
      </Field>
      <Field label="Name" required><Input value={v.name} onChange={(_, x) => setV({ ...v, name: x.value })} placeholder="Intercessors" /></Field>
    </FormDialog>
  )
}

function Rename({ chain, onClose, onSaved }: { chain: PrayerChainRow; onClose: () => void; onSaved: () => void }) {
  const [name, setName] = useState(chain.name)
  return (
    <FormDialog open title="Rename the chain" submit="Save" onClose={onClose}
      onSubmit={async () => { await patch(`/api/prayer-chains/${chain.id}`, { name }); onSaved() }}>
      <Field label="Name" required><Input value={name} onChange={(_, x) => setName(x.value)} /></Field>
    </FormDialog>
  )
}

function Members({ chain, onClose, onSaved }: { chain: PrayerChainRow; onClose: () => void; onSaved: () => void }) {
  const [people, setPeople] = useState<{ id: string; name: string }[] | null>(null)
  const [chosen, setChosen] = useState<string[]>(chain.members.map((m) => m.id))
  useEffect(() => { void get<{ id: string; name: string }[]>('/api/prayer-chains/people').then(setPeople) }, [])
  return (
    <FormDialog open title={`Who is on ${chain.name}`} submit="Save" onClose={onClose}
      onSubmit={async () => { await put(`/api/prayer-chains/${chain.id}/members`, { user_ids: chosen }); onSaved() }}>
      <p>Staff accounts of the church. They will read every request sent to this chain.</p>
      {people === null ? <Loading /> : people.map((p) => (
        <Checkbox key={p.id} label={p.name} checked={chosen.includes(p.id)} onChange={(_, x) => setChosen(x.checked ? [...chosen, p.id] : chosen.filter((c) => c !== p.id))} />
      ))}
    </FormDialog>
  )
}
