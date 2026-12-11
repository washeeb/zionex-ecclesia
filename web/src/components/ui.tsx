import {
  Button, Dialog, DialogActions, DialogBody, DialogContent, DialogSurface, DialogTitle, Field, Input, MessageBar, MessageBarBody, Spinner, Textarea,
  makeStyles, tokens,
} from '@fluentui/react-components'
import { SearchRegular } from '@fluentui/react-icons'
import { ExportMenu, PageHead } from '@washeeb/zionex-office-ui'
import { useState, type ReactNode } from 'react'
import { ApiError } from '../api'

export const useUi = makeStyles({
  // Inside the ZionEX page area (PageBody), which scrolls and pads; sections stack with the Suite's spacing.
  page: { display: 'flex', flexDirection: 'column', gap: tokens.spacingVerticalL },
  header: { display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: tokens.spacingHorizontalM, flexWrap: 'wrap' },
  title: { margin: 0, fontSize: tokens.fontSizeHero700, lineHeight: tokens.lineHeightHero700, fontWeight: tokens.fontWeightSemibold },
  muted: { color: tokens.colorNeutralForeground3 },
  row: { display: 'flex', gap: tokens.spacingHorizontalS, alignItems: 'center', flexWrap: 'wrap' },
  // Children keep their height: in a dialog taller than the screen the column scrolls instead of squashing them
  // (a two-line message bar was squeezed to one line and ran into the next field).
  form: { display: 'flex', flexDirection: 'column', gap: tokens.spacingVerticalM, '& > *': { flexShrink: 0 } },
  card: {
    padding: tokens.spacingHorizontalL, borderRadius: tokens.borderRadiusXLarge, backgroundColor: tokens.colorNeutralBackground1,
    border: `1px solid ${tokens.colorNeutralStroke2}`, boxShadow: tokens.shadow4,
    // A wide table scrolls inside its card on a phone instead of squeezing columns on top of each other.
    overflowX: 'auto',
  },
  // A record's facts as label over value, in as many columns as fit.
  facts: { display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(180px, 1fr))', gap: tokens.spacingVerticalM, margin: 0,
    '& dd': { margin: 0 } },
  // Lists with several columns keep a readable width; the card scrolls sideways below it.
  wide: { minWidth: '600px' },
})

/** A page's heading, in the ZionEX shape (title, one line on what the page is for, actions on the right). */
export function PageHeader({ title, intro, actions }: { title: string; intro?: string; actions?: ReactNode }) {
  return <PageHead title={title} hint={intro} actions={actions} />
}

/**
 * Above every list, as in the ZionEX Suite: a search box that narrows the list as you type, and Export (Excel, CSV,
 * Print). The export gives the whole list as you may see it (with the list's search and filters, given as exportQuery).
 */
/** "Find a member" stays as it is; "staff" becomes "Search staff". */
export const searchLabel = (label?: string) => (label && /^find\b/i.test(label) ? label : `Search ${label ?? ''}`.trim())

export function ListBar({ q, onQ, label, exportList, exportQuery, name, total, children }: {
  /** Without onQ the list has no search box (filters only). */
  q?: string; onQ?: (q: string) => void; label?: string; exportList?: string; exportQuery?: string; name: string; total: number | null; children?: ReactNode
}) {
  const ui = useUi()
  return (
    <div className={ui.row} style={{ justifyContent: 'space-between' }}>
      {onQ ? <Input value={q ?? ''} onChange={(_, d) => onQ(d.value)} contentBefore={<SearchRegular />} placeholder={searchLabel(label)} aria-label={searchLabel(label)}
        style={{ minWidth: 0, width: 'min(360px, 100%)' }} /> : <span />}
      <div className={ui.row}>
        {children}
        {exportList && <ExportMenu url={`/api/export/${exportList}`} name={name} query={exportQuery} total={total} formats={['xlsx', 'csv']} />}
      </div>
    </div>
  )
}

/** Whether a row holds what was typed (any of its words, any case). */
export function matches(q: string, ...text: (string | null | undefined)[]): boolean {
  const words = q.toLowerCase().split(/\s+/).filter(Boolean)
  const hay = text.filter(Boolean).join(' ').toLowerCase()
  return words.every((w) => hay.includes(w))
}

export function ErrorBar({ error }: { error: unknown }) {
  if (!error) return null
  const text = error instanceof Error ? error.message : String(error)
  return (
    <MessageBar intent="error">
      <MessageBarBody>{text}</MessageBarBody>
    </MessageBar>
  )
}

export function Loading() {
  return <Spinner label="Loading…" />
}

/** A dialog with a form: runs onSubmit, shows its error, closes when it succeeds. */
export function FormDialog(props: {
  open: boolean; title: string; submit: string; onClose: () => void; onSubmit: () => Promise<void>; children: ReactNode; danger?: boolean
  /** False for a dialog that only reports something (its one button closes it). */
  cancel?: false
}) {
  const ui = useUi()
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<unknown>(null)
  const run = async () => {
    setBusy(true)
    setError(null)
    try {
      await props.onSubmit()
      props.onClose()
    } catch (e) {
      setError(e instanceof ApiError || e instanceof Error ? e : String(e))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Dialog open={props.open} onOpenChange={(_, d) => !d.open && props.onClose()}>
      <DialogSurface>
        <form onSubmit={(e) => { e.preventDefault(); void run() }}>
          <DialogBody>
            <DialogTitle>{props.title}</DialogTitle>
            <DialogContent className={ui.form}>
              <ErrorBar error={error} />
              {props.children}
            </DialogContent>
            <DialogActions>
              {props.cancel !== false && <Button onClick={props.onClose} disabled={busy}>Cancel</Button>}
              {/* disabledFocusable, not disabled: a disabled button drops focus out of the dialog, and the dialog's own
                  buttons then end up hidden from screen readers. */}
              <Button type="submit" appearance="primary" disabledFocusable={busy}>{busy ? 'Working…' : props.submit}</Button>
            </DialogActions>
          </DialogBody>
        </form>
      </DialogSurface>
    </Dialog>
  )
}

/** Asks for a reason, then runs the action (closing, switching off): the reason goes into the audit trail. */
export function ReasonDialog(props: { open: boolean; title: string; what: string; submit: string; onClose: () => void; onSubmit: (reason: string) => Promise<void> }) {
  const [reason, setReason] = useState('')
  return (
    <FormDialog open={props.open} title={props.title} submit={props.submit} onClose={() => { setReason(''); props.onClose() }}
      onSubmit={() => props.onSubmit(reason)}>
      <p>{props.what}</p>
      <Field label="Reason (kept in the audit trail)" required>
        <Textarea value={reason} onChange={(_, d) => setReason(d.value)} />
      </Field>
    </FormDialog>
  )
}
