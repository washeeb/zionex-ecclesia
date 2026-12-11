import {
  Badge, Button, Dialog, DialogActions, DialogBody, DialogContent, DialogSurface, DialogTitle, Field, Input, MessageBar, MessageBarBody, Select,
  makeStyles, tokens,
} from '@fluentui/react-components'
import { useState } from 'react'
import { get, post, api } from '../api'
import { ErrorBar } from '../components/ui'
import { FIELDS, ROLES, labelOf, shown } from './fields'
import { useCard } from './Frame'
import type { Details, Person, Profile } from './types'

const useStyles = makeStyles({
  list: { display: 'grid', gridTemplateColumns: 'minmax(110px, auto) 1fr', columnGap: tokens.spacingHorizontalL, rowGap: tokens.spacingVerticalS, margin: 0 },
  term: { color: tokens.colorNeutralForeground3 },
  value: { margin: 0, overflowWrap: 'anywhere' },
  head: { display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: tokens.spacingHorizontalS, flexWrap: 'wrap' },
  h: { margin: 0, fontSize: tokens.fontSizeBase400, fontWeight: tokens.fontWeightSemibold },
  form: { display: 'flex', flexDirection: 'column', gap: tokens.spacingVerticalM },
})

/** Ask the office to change someone's details; only what differs is sent, and nothing changes until they approve it. */
function ChangeDialog({ person, onClose, onSent }: { person: Person; onClose: () => void; onSent: (message: string) => void }) {
  const s = useStyles()
  const start = { ...person.details, ...(person.pending?.changes ?? {}) }
  const [values, setValues] = useState<Details>(start)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<unknown>(null)
  const changed = FIELDS.filter((f) => (values[f.key] ?? '') !== (person.details[f.key] ?? ''))
  const send = async () => {
    setBusy(true)
    setError(null)
    try {
      const details = Object.fromEntries(changed.map((f) => [f.key, values[f.key] ?? '']))
      const r = await post<{ message: string }>('/my-api/profile/changes', { member_id: person.id, details })
      onSent(r.message)
    } catch (e) {
      setError(e)
    } finally {
      setBusy(false)
    }
  }
  return (
    <Dialog open onOpenChange={(_, d) => { if (!d.open) onClose() }}>
      <DialogSurface>
        <form onSubmit={(e) => { e.preventDefault(); void send() }}>
          <DialogBody>
            <DialogTitle>Ask for a change</DialogTitle>
            <DialogContent className={s.form}>
              <p style={{ margin: 0 }}>The church office checks the change before it is made. You will get a notification when they have.</p>
              <ErrorBar error={error} />
              {FIELDS.map((f) => (
                <Field key={f.key} label={f.label}>
                  {f.choices ? (
                    <Select value={values[f.key] ?? ''} onChange={(_, d) => setValues({ ...values, [f.key]: d.value })}>
                      <option value="">Not given</option>
                      {Object.entries(f.choices).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                    </Select>
                  ) : (
                    <Input type={f.kind === 'date' ? 'date' : f.kind === 'email' ? 'email' : f.kind === 'tel' ? 'tel' : 'text'} value={values[f.key] ?? ''}
                      onChange={(_, d) => setValues({ ...values, [f.key]: d.value })} />
                  )}
                </Field>
              ))}
            </DialogContent>
            <DialogActions>
              <Button appearance="secondary" onClick={onClose}>Cancel</Button>
              <Button type="submit" appearance="primary" disabled={busy || changed.length === 0}>Send to the office</Button>
            </DialogActions>
          </DialogBody>
        </form>
      </DialogSurface>
    </Dialog>
  )
}

function PersonCard({ person, title, onAsk, onWithdraw }: { person: Person; title: string; onAsk: () => void; onWithdraw: () => void }) {
  const s = useStyles()
  const card = useCard()
  return (
    <section className={card} aria-label={title}>
      <div className={s.head}>
        <h2 className={s.h}>{title} <Badge appearance="tint">{person.number}</Badge></h2>
        <Button size="small" onClick={onAsk}>Ask for a change</Button>
      </div>
      {person.pending && (
        <MessageBar intent="info">
          <MessageBarBody>
            Waiting for the office: {Object.entries(person.pending.changes).map(([k, v]) => `${labelOf(k)} to ${shown(k, v)}`).join('; ')}.{' '}
            <Button size="small" appearance="transparent" onClick={onWithdraw}>Withdraw</Button>
          </MessageBarBody>
        </MessageBar>
      )}
      <dl className={s.list}>
        {FIELDS.map((f) => (
          <div key={f.key} style={{ display: 'contents' }}>
            <dt className={s.term}>{f.label}</dt>
            <dd className={s.value}>{shown(f.key, person.details[f.key])}</dd>
          </div>
        ))}
      </dl>
    </section>
  )
}

/** The member's details, their household, and the children they look after (part 11a). */
export function ProfilePage({ profile, reload }: { profile: Profile; reload: () => void }) {
  const card = useCard()
  const [asking, setAsking] = useState<Person | null>(null)
  const [note, setNote] = useState<string | null>(null)
  const [error, setError] = useState<unknown>(null)
  const withdraw = (p: Person) => {
    if (!p.pending) return
    api('DELETE', `/my-api/profile/changes/${p.pending.id}`).then(() => { setNote('Withdrawn.'); reload() }).catch(setError)
  }
  const last = profile.last_decision
  return (
    <>
      {note && <MessageBar intent="success"><MessageBarBody>{note}</MessageBarBody></MessageBar>}
      <ErrorBar error={error} />
      {last?.status === 'declined' && (
        <MessageBar intent="warning"><MessageBarBody>Your last request was not approved. The office said: {last.reason}</MessageBarBody></MessageBar>
      )}
      <PersonCard person={profile.me} title="Your details" onAsk={() => setAsking(profile.me)} onWithdraw={() => withdraw(profile.me)} />
      {profile.household && (
        <section className={card} aria-label="Your household">
          <h2 style={{ margin: 0, fontSize: tokens.fontSizeBase400, fontWeight: tokens.fontWeightSemibold }}>{profile.household.name}</h2>
          {profile.household.people.length === 0 ? <p style={{ margin: 0 }}>Nobody else is in your household on the church's record.</p> : (
            <ul style={{ margin: 0, paddingInlineStart: tokens.spacingHorizontalXL }}>
              {profile.household.people.map((p) => <li key={p.id}>{p.first_name}{p.role ? `, ${(ROLES[p.role] ?? p.role).toLowerCase()}` : ''}</li>)}
            </ul>
          )}
        </section>
      )}
      {profile.children.map((c) => (
        <PersonCard key={c.id} person={c} title={c.details.first_name ?? 'Child'} onAsk={() => setAsking(c)} onWithdraw={() => withdraw(c)} />
      ))}
      {asking && <ChangeDialog person={asking} onClose={() => setAsking(null)} onSent={(m) => { setAsking(null); setNote(m); reload() }} />}
    </>
  )
}

export const loadProfile = () => get<Profile>('/my-api/profile')
