import {
  Button, Dialog, DialogActions, DialogBody, DialogContent, DialogSurface, DialogTitle, Field, MessageBar, MessageBarBody, Spinner, Textarea,
  makeStyles, tokens,
} from '@fluentui/react-components'
import { useState, type ReactNode } from 'react'
import { ApiError } from '../api'

export const useUi = makeStyles({
  page: { display: 'flex', flexDirection: 'column', gap: tokens.spacingVerticalL, maxWidth: '1100px' },
  header: { display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: tokens.spacingHorizontalM, flexWrap: 'wrap' },
  title: { margin: 0, fontSize: tokens.fontSizeHero700, lineHeight: tokens.lineHeightHero700, fontWeight: tokens.fontWeightSemibold },
  muted: { color: tokens.colorNeutralForeground3 },
  row: { display: 'flex', gap: tokens.spacingHorizontalS, alignItems: 'center', flexWrap: 'wrap' },
  form: { display: 'flex', flexDirection: 'column', gap: tokens.spacingVerticalM },
  card: {
    padding: tokens.spacingHorizontalL, borderRadius: tokens.borderRadiusLarge, backgroundColor: tokens.colorNeutralBackground1,
    border: `1px solid ${tokens.colorNeutralStroke2}`, boxShadow: tokens.shadow4,
    // A wide table scrolls inside its card on a phone instead of squeezing columns on top of each other.
    overflowX: 'auto',
  },
  // Lists with several columns keep a readable width; the card scrolls sideways below it.
  wide: { minWidth: '600px' },
})

export function PageHeader({ title, intro, actions }: { title: string; intro?: string; actions?: ReactNode }) {
  const ui = useUi()
  return (
    <div>
      <div className={ui.header}>
        <h1 className={ui.title}>{title}</h1>
        {actions && <div className={ui.row}>{actions}</div>}
      </div>
      {intro && <p className={ui.muted}>{intro}</p>}
    </div>
  )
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
              <Button onClick={props.onClose} disabled={busy}>Cancel</Button>
              <Button type="submit" appearance="primary" disabled={busy}>{busy ? 'Working…' : props.submit}</Button>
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
