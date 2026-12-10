import { Button, Checkbox, Field, Input, Select, Textarea } from '@fluentui/react-components'
import { AddRegular } from '@fluentui/react-icons'
import { DataTable, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useState } from 'react'
import { get, patch, post } from '../../api'
import { ErrorBar, FormDialog, ListBar, matches, PageHeader, useUi } from '../../components/ui'
import type { Template } from './types'

/** Wordings the church sends often (welcome, reminders, birthdays), shared by everyone who sends messages. */
export function TemplatesPage() {
  const ui = useUi()
  const [q, setQ] = useState('')
  const [all, setAll] = useState(false)
  const [tick, setTick] = useState(0)
  const [open, setOpen] = useState<Template | 'new' | null>(null)
  const { data, loading, error } = useLoad(() => get<{ rows: Template[]; placeholders: Record<string, string> }>(`/api/message-templates${all ? '?all=1' : ''}`), [all, tick])
  const rows = (data?.rows ?? []).filter((t) => matches(q, t.name, t.body, t.subject))
  const columns: Column<Template>[] = [
    { key: 'name', label: 'Name', render: (t) => <Button appearance="transparent" style={{ padding: 0, minWidth: 0 }} onClick={() => setOpen(t)}>{t.name}</Button> },
    { key: 'channel', label: 'For', render: (t) => (t.channel === 'sms' ? 'SMS' : 'E-mail') },
    { key: 'words', label: 'Wording', render: (t) => (t.subject ? `${t.subject}: ` : '') + (t.body.length > 90 ? `${t.body.slice(0, 90)}…` : t.body) },
    { key: 'off', label: '', render: (t) => (t.is_active === false ? <span className={ui.muted}>Not in use</span> : '') },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Saved wordings" intro="Wordings to start a message from. {first_name} and the other marks are filled in for each person."
        actions={<Button appearance="primary" icon={<AddRegular />} onClick={() => setOpen('new')}>Add a wording</Button>} />
      <ErrorBar error={error} />
      <ListBar q={q} onQ={setQ} label="Find a wording" name="wordings" total={rows.length}>
        <Checkbox label="Show those not in use" checked={all} onChange={(_, x) => setAll(!!x.checked)} />
      </ListBar>
      <div className={ui.card}>
        <DataTable label="Saved wordings" columns={columns} rows={rows} loading={loading} minWidth={600} empty={q ? 'No wording matches.' : 'No wordings saved yet.'} />
      </div>
      {open && <TemplateDialog t={open === 'new' ? null : open} placeholders={data?.placeholders ?? {}} onClose={() => setOpen(null)} onSaved={() => setTick((x) => x + 1)} />}
    </div>
  )
}

function TemplateDialog({ t, placeholders, onClose, onSaved }: { t: Template | null; placeholders: Record<string, string>; onClose: () => void; onSaved: () => void }) {
  const ui = useUi()
  const [d, setD] = useState({ name: t?.name ?? '', channel: t?.channel ?? 'sms', subject: t?.subject ?? '', body: t?.body ?? '', is_active: t?.is_active ?? true })
  return (
    <FormDialog open title={t ? t.name : 'Add a wording'} submit="Save" onClose={onClose}
      onSubmit={async () => { if (t) await patch(`/api/message-templates/${t.id}`, d); else await post('/api/message-templates', d); onSaved() }}>
      <Field label="Name" required><Input value={d.name} onChange={(_, x) => setD({ ...d, name: x.value })} maxLength={100} /></Field>
      <Field label="For">
        <Select value={d.channel} onChange={(_, x) => setD({ ...d, channel: x.value as Template['channel'] })}><option value="sms">SMS</option><option value="email">E-mail</option></Select>
      </Field>
      {d.channel === 'email' && <Field label="Subject"><Input value={d.subject} onChange={(_, x) => setD({ ...d, subject: x.value })} maxLength={150} /></Field>}
      <Field label="Wording" required hint={`Marks: ${Object.entries(placeholders).map(([k, v]) => `${k} (${v.toLowerCase()})`).join(', ')}`}>
        <Textarea value={d.body} onChange={(_, x) => setD({ ...d, body: x.value })} rows={d.channel === 'sms' ? 5 : 10} />
      </Field>
      {t && <Checkbox label="In use" checked={d.is_active} onChange={(_, x) => setD({ ...d, is_active: !!x.checked })} />}
      {d.channel === 'sms' && <span className={ui.muted}>{d.body.length} characters</span>}
    </FormDialog>
  )
}
