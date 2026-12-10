import { Badge, Button, MessageBar, MessageBarBody, makeStyles, mergeClasses, tokens } from '@fluentui/react-components'
import { CheckmarkCircleFilled, CircleRegular } from '@fluentui/react-icons'
import { useCallback, useEffect, useState, type ReactNode } from 'react'
import { get, post } from '../api'
import { ErrorBar, Loading, PageHeader, useUi } from '../components/ui'
import { go } from '../router'
import { useSession } from '../session'
import { ECCLESIA } from '../brand'
import { ChurchDetailsForm } from './ChurchDetails'
import { DepartmentsPanel } from './Departments'
import { LicencePanel } from './Licence'
import { RoleTitles } from './Roles'
import { TwoStepChoices } from './SetUpTwoStep'
import { StructureTree } from './Structure'

type Status = { completed_at: string | null; steps: Record<string, boolean> }

const useStyles = makeStyles({
  layout: { display: 'grid', gridTemplateColumns: '240px 1fr', gap: tokens.spacingHorizontalXL, '@media (max-width: 900px)': { gridTemplateColumns: '1fr' } },
  steps: { display: 'flex', flexDirection: 'column', gap: '2px' },
  step: { justifyContent: 'flex-start' },
  current: { backgroundColor: tokens.colorBrandBackground2, fontWeight: tokens.fontWeightSemibold },
})

const STEPS: { key: string; title: string; intro: string; optional?: boolean }[] = [
  { key: 'licence', title: 'Licence', intro: 'Nothing can be changed until the licence is entered. Send the installation code to SyncLytics and paste the key you receive.' },
  { key: 'details', title: 'Church details', intro: 'The name, contact details and logo shown on the sign-in page, receipts and messages. Switch off the levels your church does not use.' },
  { key: 'structure', title: 'Structure', intro: 'Add your areas, districts and assemblies (at least one assembly). You can add more any time.' },
  { key: 'departments', title: 'Departments', intro: 'Tick the departments your church has and add any others.' },
  { key: 'roles', title: 'Role titles', intro: 'Rename the starting roles to the titles your church uses.', optional: true },
  { key: 'second_step', title: 'Your second step', intro: 'As super admin you can do everything, so your sign-in needs a second step.' },
  { key: 'email', title: 'Test e-mail', intro: 'Sign-in codes and messages go by e-mail. Send yourself a test to be sure it arrives.', optional: true },
]

export function Setup() {
  const s = useStyles()
  const ui = useUi()
  const { refresh } = useSession()
  const [status, setStatus] = useState<Status | null>(null)
  const [at, setAt] = useState(0)
  const [error, setError] = useState<unknown>(null)
  const [sent, setSent] = useState<string | null>(null)
  const load = useCallback(() => get<Status>('/api/setup').then(setStatus).catch(setError), [])
  useEffect(() => { void load() }, [load])
  if (!status) return error ? <ErrorBar error={error} /> : <Loading />
  const step = STEPS[at]
  const done = (k: string) => (k === 'email' ? !!sent : status.steps[k])
  const licensed = status.steps.licence
  const next = () => { void load(); setAt(Math.min(at + 1, STEPS.length - 1)) }

  const body: Record<string, ReactNode> = {
    licence: <LicencePanel onActivated={next} />,
    details: <ChurchDetailsForm onSaved={() => void load()} />,
    structure: <StructureTree />,
    departments: <DepartmentsPanel />,
    roles: <RoleTitles />,
    second_step: status.steps.second_step ? <p>Done: your sign-in has a second step.</p> : <TwoStepChoices onDone={() => void load().then(refresh)} />,
    email: (
      <div className={ui.row}>
        <Button onClick={() => { setError(null); void post<{ sent_to: string }>('/api/setup/test-email').then((r) => setSent(r.sent_to)).catch(setError) }}>Send me a test e-mail</Button>
        {sent && <span>Sent to {sent}. Check that it arrived (and the spam folder).</span>}
      </div>
    ),
  }

  return (
    <div className={ui.page}>
      <PageHeader title="Set-up" intro="A few steps to get the church ready. You can come back to any of them later." />
      {status.completed_at && <MessageBar intent="success"><MessageBarBody>The set-up was finished on {new Date(status.completed_at).toLocaleDateString()}. You can still change anything here.</MessageBarBody></MessageBar>}
      <div className={s.layout}>
        <nav className={s.steps} aria-label="Set-up steps">
          {STEPS.map((x, i) => (
            <Button key={x.key} appearance="subtle" className={mergeClasses(s.step, i === at && s.current)} aria-current={i === at ? 'step' : undefined}
              icon={done(x.key) ? <CheckmarkCircleFilled color={ECCLESIA.highlight} /> : <CircleRegular />} onClick={() => setAt(i)}
              disabled={!licensed && x.key !== 'licence' && x.key !== 'second_step'}>
              {i + 1}. {x.title}
            </Button>
          ))}
        </nav>
        <div className={ui.card}>
          <div className={ui.header}>
            <h2 style={{ margin: 0 }}>{step.title}</h2>
            {step.optional && <Badge appearance="tint">Optional</Badge>}
          </div>
          <p className={ui.muted}>{step.intro}</p>
          <ErrorBar error={error} />
          {body[step.key]}
          <div className={ui.row} style={{ marginTop: tokens.spacingVerticalL }}>
            {at > 0 && <Button onClick={() => setAt(at - 1)}>Back</Button>}
            {at < STEPS.length - 1 && <Button appearance="primary" onClick={next} disabled={!licensed && step.key === 'licence'}>Next</Button>}
            {at === STEPS.length - 1 && (
              <Button appearance="primary" disabled={!STEPS.every((x) => x.optional || done(x.key))}
                onClick={() => void post('/api/setup/finish').then(load).then(() => go('/')).catch(setError)}>Finish the set-up</Button>
            )}
          </div>
        </div>
      </div>
    </div>
  )
}
