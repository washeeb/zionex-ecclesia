import { Badge, Button, Checkbox, Field, Input, ProgressBar, Select, Tab, TabList, Textarea } from '@fluentui/react-components'
import { AddRegular, ArrowLeftRegular } from '@fluentui/react-icons'
import { Card, DataTable, Pager, rememberPage, useLoad, type Column } from '@washeeb/zionex-office-ui'
import { useCallback, useEffect, useState } from 'react'
import { get, patch, post } from '../../api'
import { ErrorBar, FormDialog, ListBar, Loading, PageHeader, ReasonDialog, matches, useUi } from '../../components/ui'
import { clearQuery, go, useQuery } from '../../router'
import { day } from '../care/Care'
import { money } from '../events/Events'

type Named = { id: string; name: string }
type Progress = { done: number; total: number; percent: number | null }
export type ProjectRow = {
  id: string; number: string; name: string; kind: string; status: 'planned' | 'active' | 'on_hold' | 'done' | 'cancelled'; unit: Named
  department: Named | null; lead: Named | null; starts_on: string | null; due_on: string | null; late: boolean; budget_minor: number | null
  currency: string; progress: Progress
}
export type Task = {
  id: string; title: string; notes: string | null; status: 'todo' | 'doing' | 'done' | 'dropped'; due_on: string | null; late: boolean
  assignee: Named | null; done_at: string | null; done_by: string | null; can_move?: boolean; can_drop?: boolean
  project?: { id: string; name: string; number: string }
}
type ProjectFull = ProjectRow & {
  description: string | null; cancel_reason: string | null; finished_on: string | null; tasks: Task[]
  updates: { id: string; body: string; by: string | null; at: string; task: string | null }[]
  statuses: Record<string, string>; task_statuses: Record<string, string>; kinds: Record<string, string>
  can: { manage: boolean; run: boolean; open: boolean }
  give_online: boolean; money_lists: { gifts: boolean; entries: boolean }
  money: { given_minor: number; income_minor: number; spent_minor: number; waiting_minor: number } | null
}
type Options = {
  places: { unit_id: string; name: string; department_id: string | null; department: string | null }[]
  kinds: Record<string, string>; currency: string; staff: Named[]; money: boolean
}

const STATUS: Record<ProjectRow['status'], { label: string; color: 'informative' | 'brand' | 'warning' | 'success' | 'danger' }> = {
  planned: { label: 'Planned', color: 'informative' }, active: { label: 'Under way', color: 'brand' }, on_hold: { label: 'On hold', color: 'warning' },
  done: { label: 'Done', color: 'success' }, cancelled: { label: 'Cancelled', color: 'danger' },
}
const TASK: Record<Task['status'], string> = { todo: 'To do', doing: 'Being done', done: 'Done', dropped: 'Dropped' }

function ProgressCell({ p }: { p: Progress }) {
  if (p.percent === null) return <span>No tasks yet</span>
  return <div style={{ minWidth: 120 }}><ProgressBar value={p.percent / 100} thickness="large" aria-label={`${p.percent}% of tasks done`} />
    <div style={{ fontSize: 12 }}>{p.done} of {p.total} tasks done</div></div>
}

/** Building projects and church programmes at the person's places, with how far each has come. */
export function ProjectsPage() {
  const ui = useUi()
  const query = useQuery()
  const [tab, setTab] = useState(query.get('late') ? 'late' : 'open')
  const [q, setQ] = useState('')
  const [page, setPage] = useState(1)
  const [per, setPer] = useState(50)
  const [starting, setStarting] = useState(false)
  useEffect(() => { if (query.get('new')) { setStarting(true); clearQuery() } }, [query])
  const params = new URLSearchParams({ ...(tab === 'late' ? { late: '1', status: 'open' } : { status: tab }), ...(q ? { q } : {}) })
  const { data, loading, error } = useLoad(() => get<{ rows: ProjectRow[]; total: number; can_start: boolean; kinds: Record<string, string> }>(
    `/api/projects?${params}&page=${page}&per_page=${per}`), [params.toString(), page, per])
  const columns: Column<ProjectRow>[] = [
    { key: 'name', label: 'Project', render: (p) => <>
      <a href={`/app/projects/${p.id}`} onClick={(e) => { e.preventDefault(); go(`/projects/${p.id}`) }}>{p.name}</a>
      <div style={{ fontSize: 12 }}>{p.number} · {data?.kinds[p.kind] ?? p.kind}</div></> },
    { key: 'place', label: 'Place', render: (p) => <>{p.unit.name}{p.department && <div style={{ fontSize: 12 }}>{p.department.name}</div>}</> },
    { key: 'lead', label: 'Lead', render: (p) => p.lead?.name ?? '' },
    { key: 'due', label: 'Due', render: (p) => (p.due_on ? <>{day(p.due_on)}{p.late && <> <Badge appearance="tint" color="danger">Late</Badge></>}</> : '') },
    { key: 'progress', label: 'Progress', render: (p) => <ProgressCell p={p.progress} /> },
    { key: 'status', label: 'Status', render: (p) => <Badge appearance="tint" color={STATUS[p.status].color}>{STATUS[p.status].label}</Badge> },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="Projects" intro="Building works, programmes and outreach: who leads each one, its tasks and how far it has come."
        actions={data?.can_start && <Button appearance="primary" icon={<AddRegular />} onClick={() => setStarting(true)}>Start a project</Button>} />
      <ErrorBar error={error} />
      <TabList selectedValue={tab} onTabSelect={(_, d) => { setTab(String(d.value)); setPage(1) }}>
        <Tab value="open">Open</Tab><Tab value="late">Past their day</Tab><Tab value="done">Done</Tab><Tab value="cancelled">Cancelled</Tab><Tab value="all">All</Tab>
      </TabList>
      <ListBar q={q} onQ={(v) => { setQ(v); setPage(1) }} label="Find a project" name="projects" total={data?.total ?? null} exportList="projects" exportQuery={params.toString()} />
      <div className={ui.card}>
        <DataTable label="Projects" columns={columns} rows={data?.rows ?? []} loading={loading} minWidth={760}
          empty={q ? 'No project matches.' : tab === 'open' ? 'No projects yet.' : 'None here.'} />
        {data && data.total > 0 && <Pager page={page} per={per} total={data.total} options={[25, 50, 100]} onPage={setPage} onPer={(n) => { setPer(n); setPage(1) }} />}
      </div>
      {starting && <ProjectDialog onClose={() => setStarting(false)} onSaved={(id) => go(`/projects/${id}`)} />}
    </div>
  )
}

/** Start a project, or change one (when `project` is given). */
/** Given towards the project and spent on it (part 8b), against its budget, with the gifts and entries behind each figure. */
function ProjectMoney({ p, money: m }: { p: ProjectFull; money: NonNullable<ProjectFull['money']> }) {
  const ui = useUi()
  const raised = m.given_minor + m.income_minor
  const left = p.budget_minor !== null ? p.budget_minor - m.spent_minor : null
  return (
    <Card title="Money">
      <dl className={ui.facts}>
        <div><dt className={ui.muted}>Given towards it</dt><dd>{money(m.given_minor, p.currency)}</dd></div>
        {m.income_minor !== 0 && <div><dt className={ui.muted}>Other income for it</dt><dd>{money(m.income_minor, p.currency)}</dd></div>}
        <div><dt className={ui.muted}>Spent on it</dt><dd>{money(m.spent_minor, p.currency)}</dd></div>
        {m.waiting_minor > 0 && <div><dt className={ui.muted}>Waiting for approval</dt><dd>{money(m.waiting_minor, p.currency)}</dd></div>}
        <div><dt className={ui.muted}>In hand</dt><dd>{money(raised - m.spent_minor, p.currency)}</dd></div>
        {left !== null && <div><dt className={ui.muted}>Left of the budget</dt>
          <dd style={{ color: left < 0 ? 'var(--colorPaletteRedForeground1)' : undefined }}>{left < 0 ? `Over by ${money(-left, p.currency)}` : money(left, p.currency)}</dd></div>}
        {p.budget_minor !== null && p.budget_minor > 0 && <div><dt className={ui.muted}>Raised of the budget</dt>
          <dd><ProgressBar value={Math.min(1, raised / p.budget_minor)} thickness="large" aria-label={`${Math.round((raised / p.budget_minor) * 100)}% of the budget raised`} />
            <span className={ui.muted}>{Math.round((raised / p.budget_minor) * 100)}%</span></dd></div>}
      </dl>
      <div className={ui.row} style={{ marginTop: 8 }}>
        {p.money_lists.gifts && <Button size="small" onClick={() => go(`/giving?project=${p.id}`)}>See the gifts</Button>}
        {p.money_lists.entries && <Button size="small" onClick={() => go(`/cash-book?project=${p.id}`)}>See the cash book entries</Button>}
        {p.give_online && <Badge appearance="tint" color="brand">Offered on the giving page</Badge>}
      </div>
    </Card>
  )
}

function ProjectDialog({ project, onClose, onSaved }: { project?: ProjectFull; onClose: () => void; onSaved: (id: string) => void }) {
  const [o, setO] = useState<Options | null>(null)
  const [failed, setFailed] = useState<unknown>(null)
  const [d, setD] = useState({
    place: '', name: project?.name ?? '', kind: project?.kind ?? 'building', description: project?.description ?? '', lead_id: project?.lead?.id ?? '',
    starts_on: project?.starts_on ?? '', due_on: project?.due_on ?? '', budget: project?.budget_minor != null ? String(project.budget_minor / 100) : '',
  })
  const [online, setOnline] = useState(project?.give_online ?? false)
  useEffect(() => {
    void get<Options>('/api/projects/options').then((x) => { setO(x); setD((v) => ({ ...v, place: v.place || (x.places[0] ? `${x.places[0].unit_id}|${x.places[0].department_id ?? ''}` : '') })) })
      .catch(setFailed)
  }, [])
  const set = (k: keyof typeof d) => (_: unknown, x: { value: string }) => setD({ ...d, [k]: x.value })
  return (
    <FormDialog open title={project ? `Change ${project.name}` : 'Start a project'} submit={project ? 'Save' : 'Start it'} onClose={onClose}
      onSubmit={async () => {
        const body = { name: d.name, kind: d.kind, description: d.description || null, lead_id: d.lead_id || null, starts_on: d.starts_on || null,
          due_on: d.due_on || null, budget_minor: d.budget.trim() ? Math.round(Number(d.budget) * 100) : null, give_online: online }
        if (body.budget_minor !== null && (Number.isNaN(body.budget_minor) || body.budget_minor < 0)) throw new Error('The budget is an amount, such as 45000.')
        if (project) { await patch(`/api/projects/${project.id}`, body); onSaved(project.id); return }
        const [unit_id, department_id] = d.place.split('|')
        const r = await post<{ id: string }>('/api/projects', { ...body, unit_id, department_id: department_id || null })
        onSaved(r.id)
      }}>
      <ErrorBar error={failed} />
      {!project && <Field label="At" required>
        <Select value={d.place} onChange={set('place')}>
          {(o?.places ?? []).map((p) => <option key={`${p.unit_id}|${p.department_id ?? ''}`} value={`${p.unit_id}|${p.department_id ?? ''}`}>{p.name}{p.department ? ` · ${p.department}` : ''}</option>)}
        </Select>
      </Field>}
      <Field label="Name" required><Input value={d.name} onChange={set('name')} maxLength={150} /></Field>
      <Field label="Kind"><Select value={d.kind} onChange={set('kind')}>{Object.entries(o?.kinds ?? project?.kinds ?? {}).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select></Field>
      <Field label="Led by" hint="A member of staff. They run the project: its tasks, who does them and its updates.">
        <Select value={d.lead_id} onChange={set('lead_id')}><option value="">Nobody yet</option>{(o?.staff ?? []).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</Select>
      </Field>
      <Field label="Starts"><Input type="date" value={d.starts_on} onChange={set('starts_on')} /></Field>
      <Field label="Due"><Input type="date" value={d.due_on} onChange={set('due_on')} /></Field>
      <Field label={`Budget${o ? ` (${o.currency})` : ''}`} hint="Leave empty if there is none."><Input inputMode="decimal" value={d.budget} onChange={set('budget')} /></Field>
      <Field label="About it"><Textarea value={d.description} onChange={set('description')} /></Field>
      {o?.money && <Checkbox checked={online} onChange={(_, x) => setOnline(x.checked === true)}
        label="Offer it on the church's giving page, so people can give towards it online" />}
    </FormDialog>
  )
}

/** Add a task to a project, or change one. */
function TaskDialog({ projectId, task, staff, onClose, onSaved }: { projectId: string; task?: Task; staff: Named[]; onClose: () => void; onSaved: () => void }) {
  const [d, setD] = useState({ title: task?.title ?? '', notes: task?.notes ?? '', assignee_id: task?.assignee?.id ?? '', due_on: task?.due_on ?? '' })
  const set = (k: keyof typeof d) => (_: unknown, x: { value: string }) => setD({ ...d, [k]: x.value })
  return (
    <FormDialog open title={task ? 'Change the task' : 'Add a task'} submit={task ? 'Save' : 'Add it'} onClose={onClose}
      onSubmit={async () => {
        const body = { title: d.title, notes: d.notes || null, assignee_id: d.assignee_id || null, due_on: d.due_on || null }
        if (task) await patch(`/api/project-tasks/${task.id}`, body); else await post(`/api/projects/${projectId}/tasks`, body)
        onSaved()
      }}>
      <Field label="What is to be done" required><Input value={d.title} onChange={set('title')} maxLength={200} /></Field>
      <Field label="Given to" hint="They are told, and see it under My tasks.">
        <Select value={d.assignee_id} onChange={set('assignee_id')}><option value="">Nobody yet</option>{staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</Select>
      </Field>
      <Field label="Due"><Input type="date" value={d.due_on} onChange={set('due_on')} /></Field>
      <Field label="Notes"><Textarea value={d.notes} onChange={set('notes')} /></Field>
    </FormDialog>
  )
}

/** The buttons that move a task along, for whoever may. */
function TaskMoves({ t, onMove }: { t: Task; onMove: (status: Task['status']) => void }) {
  if (!t.can_move) return null
  return (
    <div style={{ display: 'flex', gap: 4, flexWrap: 'wrap' }}>
      {t.status === 'todo' && <Button size="small" onClick={() => onMove('doing')}>Start</Button>}
      {(t.status === 'todo' || t.status === 'doing') && <Button size="small" appearance="primary" onClick={() => onMove('done')}>Done</Button>}
      {(t.status === 'done' || t.status === 'dropped') && <Button size="small" onClick={() => onMove('todo')}>Not done</Button>}
      {t.can_drop && (t.status === 'todo' || t.status === 'doing') && <Button size="small" appearance="subtle" onClick={() => onMove('dropped')}>Drop</Button>}
    </div>
  )
}

/** One project: its details, tasks, and the updates on how it is going. */
export function ProjectDetail({ id }: { id: string }) {
  const ui = useUi()
  const [p, setP] = useState<ProjectFull | null>(null)
  const [staff, setStaff] = useState<Named[]>([])
  const [error, setError] = useState<unknown>(null)
  const [dialog, setDialog] = useState<'edit' | 'task' | 'cancel' | null>(null)
  const [editing, setEditing] = useState<Task | null>(null)
  const [note, setNote] = useState('')
  const [noteTask, setNoteTask] = useState('')
  const load = useCallback(() => get<ProjectFull>(`/api/projects/${id}`).then(setP).catch(setError), [id])
  useEffect(() => { void load() }, [load])
  const run = p?.can.run
  useEffect(() => { if (run) void get<Options>('/api/projects/options').then((o) => setStaff(o.staff)).catch(() => undefined) }, [run])
  const label = p ? `${p.number} ${p.name}` : null
  useEffect(() => {
    if (!label) return
    document.title = `${label} · ${document.title.split(' · ').pop()}`
    rememberPage(`/projects/${id}`, label)
  }, [label, id])
  if (!p) return error ? <ErrorBar error={error} /> : <Loading />
  const act = async (fn: () => Promise<unknown>) => { setError(null); try { await fn(); await load() } catch (e) { setError(e) } }
  const mine = p.tasks.filter((t) => t.can_move)
  const canPost = p.can.open && (p.can.run || mine.length > 0)

  return (
    <div className={ui.page}>
      <div><Button appearance="subtle" icon={<ArrowLeftRegular />} onClick={() => go('/projects')}>Projects</Button></div>
      <PageHeader title={p.name} intro={`${p.number} · ${p.kinds[p.kind] ?? p.kind} · ${p.unit.name}${p.department ? ` · ${p.department.name}` : ''}${p.lead ? ` · led by ${p.lead.name}` : ''}`}
        actions={(p.can.run || p.can.manage) && (
          <div className={ui.row}>
            {p.can.open && p.can.run && p.status !== 'active' && <Button appearance="primary" onClick={() => void act(() => post(`/api/projects/${id}/status`, { status: 'active' }))}>
              {p.status === 'planned' ? 'Start the work' : 'Carry on'}</Button>}
            {p.can.open && p.can.run && p.status === 'active' && <Button onClick={() => void act(() => post(`/api/projects/${id}/status`, { status: 'on_hold' }))}>Put on hold</Button>}
            {p.can.open && p.can.run && <Button onClick={() => void act(() => post(`/api/projects/${id}/status`, { status: 'done' }))}>Mark done</Button>}
            {p.status === 'done' && p.can.manage && <Button onClick={() => void act(() => post(`/api/projects/${id}/status`, { status: 'active' }))}>Open again</Button>}
            {p.can.open && p.can.manage && <Button onClick={() => setDialog('edit')}>Change</Button>}
            {p.status !== 'cancelled' && p.can.manage && <Button appearance="subtle" onClick={() => setDialog('cancel')}>Cancel the project</Button>}
          </div>
        )} />
      <ErrorBar error={error} />
      <div className={ui.row}>
        <Badge appearance="tint" color={STATUS[p.status].color}>{STATUS[p.status].label}</Badge>
        {p.late && <Badge appearance="tint" color="danger">Past the day it was due</Badge>}
      </div>

      <Card title="About it">
        <dl className={ui.facts}>
          <div><dt className={ui.muted}>Progress</dt><dd><ProgressCell p={p.progress} /></dd></div>
          {p.starts_on && <div><dt className={ui.muted}>Starts</dt><dd>{day(p.starts_on)}</dd></div>}
          {p.due_on && <div><dt className={ui.muted}>Due</dt><dd>{day(p.due_on)}</dd></div>}
          {p.finished_on && <div><dt className={ui.muted}>Finished</dt><dd>{day(p.finished_on)}</dd></div>}
          {p.budget_minor !== null && <div><dt className={ui.muted}>Budget</dt><dd>{money(p.budget_minor, p.currency)}</dd></div>}
          {p.cancel_reason && <div><dt className={ui.muted}>Why it was cancelled</dt><dd>{p.cancel_reason}</dd></div>}
        </dl>
        {p.description && <p style={{ whiteSpace: 'pre-wrap', marginBottom: 0 }}>{p.description}</p>}
      </Card>

      {p.money && <ProjectMoney p={p} money={p.money} />}

      <Card title={`Tasks (${p.tasks.filter((t) => t.status !== 'dropped').length})`}>
        <div className={ui.row} style={{ marginBottom: 8 }}>
          {p.can.open && p.can.run && <Button size="small" icon={<AddRegular />} onClick={() => setDialog('task')}>Add a task</Button>}
          {p.tasks.length > 0 && <Button size="small" appearance="subtle" onClick={() => { window.location.href = `/api/export/tasks?format=xlsx&project_id=${id}` }}>Export the tasks</Button>}
        </div>
        {p.tasks.length === 0 && <p className={ui.muted}>No tasks yet.</p>}
        {p.tasks.map((t) => (
          <div key={t.id} style={{ display: 'flex', gap: 12, justifyContent: 'space-between', alignItems: 'flex-start', padding: '8px 0', borderTop: '1px solid var(--colorNeutralStroke2)' }}>
            <div style={{ opacity: t.status === 'dropped' ? 0.6 : 1 }}>
              <div><span style={{ textDecoration: t.status === 'done' || t.status === 'dropped' ? 'line-through' : undefined }}>{t.title}</span>{' '}
                <Badge appearance="tint" color={t.status === 'done' ? 'success' : t.status === 'doing' ? 'brand' : 'informative'}>{TASK[t.status]}</Badge>
                {t.late && <> <Badge appearance="tint" color="danger">Late</Badge></>}</div>
              <div className={ui.muted}>{[t.assignee ? `Given to ${t.assignee.name}` : 'Not given to anyone', t.due_on && `due ${day(t.due_on)}`,
                t.done_by && `done by ${t.done_by}`].filter(Boolean).join(' · ')}</div>
              {t.notes && <div style={{ whiteSpace: 'pre-wrap' }}>{t.notes}</div>}
            </div>
            {p.can.open && <div style={{ display: 'flex', gap: 4 }}>
              <TaskMoves t={t} onMove={(s) => void act(() => post(`/api/project-tasks/${t.id}/status`, { status: s }))} />
              {p.can.run && <Button size="small" appearance="subtle" onClick={() => setEditing(t)}>Change</Button>}
            </div>}
          </div>
        ))}
      </Card>

      <Card title="Updates">
        {canPost && (
          <form onSubmit={(e) => {
            e.preventDefault()
            void act(async () => { await post(`/api/projects/${id}/updates`, { body: note, task_id: noteTask || null }); setNote(''); setNoteTask('') })
          }} style={{ display: 'grid', gap: 8, marginBottom: 12 }}>
            <Field label="How is it going?"><Textarea value={note} onChange={(_, x) => setNote(x.value)} maxLength={4000} /></Field>
            <div className={ui.row}>
              <Select aria-label="About" value={noteTask} onChange={(_, x) => setNoteTask(x.value)}>
                {p.can.run && <option value="">The whole project</option>}
                {!p.can.run && <option value="" disabled>Choose your task</option>}
                {(p.can.run ? p.tasks : mine).map((t) => <option key={t.id} value={t.id}>{t.title}</option>)}
              </Select>
              <Button type="submit" appearance="primary" disabled={!note.trim() || (!p.can.run && !noteTask)}>Post the update</Button>
            </div>
          </form>
        )}
        {p.updates.length === 0 && <p className={ui.muted}>Nothing posted yet.</p>}
        {p.updates.map((u) => (
          <div key={u.id} style={{ marginBottom: 12 }}>
            <div className={ui.muted}>{new Date(u.at).toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })}
              {u.by ? ` · ${u.by}` : ''}{u.task ? ` · ${u.task}` : ''}</div>
            <div style={{ whiteSpace: 'pre-wrap' }}>{u.body}</div>
          </div>
        ))}
      </Card>

      {dialog === 'edit' && <ProjectDialog project={p} onClose={() => setDialog(null)} onSaved={() => { setDialog(null); void load() }} />}
      {dialog === 'task' && <TaskDialog projectId={id} staff={staff} onClose={() => setDialog(null)} onSaved={() => { setDialog(null); void load() }} />}
      {editing && <TaskDialog projectId={id} task={editing} staff={staff} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); void load() }} />}
      <ReasonDialog open={dialog === 'cancel'} title={`Cancel ${p.name}`} what="Why is it cancelled?" submit="Cancel the project" onClose={() => setDialog(null)}
        onSubmit={async (reason) => { await post(`/api/projects/${id}/cancel`, { reason }); setDialog(null); await load() }} />
    </div>
  )
}

/** The tasks given to the person, on any project. */
export function MyTasksPage() {
  const ui = useUi()
  const [tab, setTab] = useState('open')
  const [q, setQ] = useState('')
  const [tick, setTick] = useState(0)
  const [failed, setFailed] = useState<unknown>(null)
  const { data, loading, error } = useLoad(() => get<{ rows: Task[] }>(`/api/my-tasks?status=${tab}`), [tab, tick])
  const rows = data?.rows.filter((t) => matches(q, t.title, t.notes, t.project?.name, t.project?.number))
  const columns: Column<Task>[] = [
    { key: 'title', label: 'Task', render: (t) => <>{t.title}{t.notes && <div style={{ fontSize: 12, whiteSpace: 'pre-wrap' }}>{t.notes}</div>}</> },
    { key: 'project', label: 'Project', render: (t) => t.project && <a href={`/app/projects/${t.project.id}`} onClick={(e) => { e.preventDefault(); go(`/projects/${t.project!.id}`) }}>{t.project.name}</a> },
    { key: 'due', label: 'Due', render: (t) => (t.due_on ? <>{day(t.due_on)}{t.late && <> <Badge appearance="tint" color="danger">Late</Badge></>}</> : '') },
    { key: 'status', label: 'Status', render: (t) => TASK[t.status] },
    { key: 'act', label: '', render: (t) => <TaskMoves t={t} onMove={(s) => {
      setFailed(null)
      void post(`/api/project-tasks/${t.id}/status`, { status: s }).then(() => setTick((x) => x + 1)).catch(setFailed)
    }} /> },
  ]
  return (
    <div className={ui.page}>
      <PageHeader title="My tasks" intro="What you have been given to do on the church's projects." />
      <ErrorBar error={error ?? failed} />
      <TabList selectedValue={tab} onTabSelect={(_, d) => setTab(String(d.value))}>
        <Tab value="open">To do</Tab><Tab value="done">Done</Tab><Tab value="all">All</Tab>
      </TabList>
      <ListBar q={q} onQ={setQ} label="Find a task" name="tasks" total={rows?.length ?? null} exportList="tasks" exportQuery="" />
      <div className={ui.card}>
        <DataTable label="My tasks" columns={columns} rows={rows ?? []} loading={loading} minWidth={640}
          empty={tab === 'open' ? 'Nothing to do. Tasks given to you show here.' : 'None here.'} />
      </div>
    </div>
  )
}
