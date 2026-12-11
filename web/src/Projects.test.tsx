import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from './App'
import { TowardsProject } from './pages/projects/Towards'

// Part 8a screens: one project's tasks and updates, and the person's own tasks.

type Reply = [number, unknown]

function server(routes: Record<string, Reply>) {
  const sent: { method: string; path: string; body: unknown }[] = []
  vi.stubGlobal('fetch', vi.fn(async (path: string, init: RequestInit) => {
    const method = init?.method ?? 'GET'
    sent.push({ method, path, body: init?.body && typeof init.body === 'string' ? JSON.parse(init.body) : null })
    const [status, body] = routes[`${method} ${path}`] ?? routes[`${method} ${path.split('?')[0]}`] ?? [404, { message: 'Not found' }]
    return new Response(JSON.stringify(body), { status })
  }))
  return sent
}

const me = { id: '1', name: 'Deacon Kofi', email: 'kofi@example.test', must_set_up_two_step: false, must_change_password: false, two_step: [], passkeys: 0, roles: [] }
const shell = { church: { name: 'Grace Chapel International', short_name: 'GCI', code: 'GCI', has_logo: false }, menu: { tabs: [], create: [] },
  prefs: { look: 'side', appearance: 'light', favourites: [], portal: null }, todo: { count: 0, url: '/todo' }, can_let_support_connect: false, idle_minutes: 0 }
const base: Record<string, Reply> = {
  'GET /api/public': [200, { installed: true, name: 'Grace Chapel International', short_name: 'GCI', has_logo: false, product: 'ZionEX Zoe' }],
  'GET /auth/me': [200, me],
  'GET /api/account/access': [200, { permissions: [], church_wide: [], rank: 0 }],
  'GET /api/licence': [200, { state: 'active', read_only: false, message: null, days_left: 300 }],
  'GET /api/notifications': [200, { unread: 0, items: [] }],
  'GET /api/shell': [200, shell],
}

const P = '0190a000-0000-7000-8000-000000000001'
const task = (id: string, title: string, status: string, can: boolean) => ({ id, title, notes: null, status, due_on: '2026-12-20', late: false,
  assignee: can ? { id: '1', name: 'Deacon Kofi' } : null, done_at: null, done_by: null, can_move: can, can_drop: false })
const project = {
  id: P, number: 'GCI-PJ000001', name: 'New chapel roof', kind: 'building', status: 'active', unit: { id: 'a1', name: 'Lamashegu Assembly' }, department: null,
  lead: { id: '9', name: 'Elder Ama' }, starts_on: '2026-12-01', due_on: '2027-03-01', late: false, budget_minor: 4500000, currency: 'GHS',
  progress: { done: 0, total: 2, percent: 0 }, description: null, cancel_reason: null, finished_on: null,
  tasks: [task('t1', 'Get three quotes', 'todo', true), task('t2', 'Book the carpenter', 'todo', false)], updates: [],
  statuses: {}, task_statuses: {}, kinds: { building: 'Building or repairs' }, can: { manage: false, run: false, open: true },
}

afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState({}, '', '/') })

describe('projects', () => {
  it('lets someone given a task move it along and post an update on it, and nothing else', async () => {
    window.history.replaceState({}, '', `/app/projects/${P}`)
    sessionStorage.clear()
    const sent = server({ ...base, [`GET /api/projects/${P}`]: [200, project], 'POST /api/project-tasks/t1/status': [200, { ok: true }],
      [`POST /api/projects/${P}/updates`]: [201, { id: 'u1' }] })
    render(<App />)
    expect(await screen.findByText('GCI-PJ000001 · Building or repairs · Lamashegu Assembly · led by Elder Ama')).toBeTruthy()
    expect(screen.getByText('GHS 45,000.00')).toBeTruthy()
    expect(screen.queryByRole('button', { name: 'Add a task' })).toBeNull()
    expect(screen.queryByRole('button', { name: 'Mark done' })).toBeNull()
    // Only their own task has buttons.
    expect(screen.getAllByRole('button', { name: 'Start' })).toHaveLength(1)
    fireEvent.click(screen.getByRole('button', { name: 'Start' }))
    await waitFor(() => expect(sent.find((s) => s.path === '/api/project-tasks/t1/status')?.body).toEqual({ status: 'doing' }))

    const box = screen.getByLabelText('How is it going?')
    box.focus()
    fireEvent.change(box, { target: { value: 'Two quotes in.' } })
    expect((screen.getByRole('button', { name: 'Post the update' }) as HTMLButtonElement).disabled).toBe(true)
    fireEvent.change(screen.getByLabelText('About'), { target: { value: 't1' } })
    fireEvent.click(screen.getByRole('button', { name: 'Post the update' }))
    await waitFor(() => expect(sent.find((s) => s.path === `/api/projects/${P}/updates`)?.body).toEqual({ body: 'Two quotes in.', task_id: 't1' }))
  })

  it('shows the person\'s own tasks with their projects', async () => {
    window.history.replaceState({}, '', '/app/my-tasks')
    sessionStorage.clear()
    server({ ...base, 'GET /api/my-tasks': [200, { rows: [{ ...task('t1', 'Get three quotes', 'doing', true), late: true,
      project: { id: P, name: 'New chapel roof', number: 'GCI-PJ000001' } }], task_statuses: {} }] })
    render(<App />)
    expect(await screen.findByText('Get three quotes')).toBeTruthy()
    expect(screen.getByText('New chapel roof')).toBeTruthy()
    expect(screen.getByText('Late')).toBeTruthy()
    expect(screen.getByRole('button', { name: 'Done' })).toBeTruthy()
  })

  it('shows what was given and spent against the budget, and opens only the lists the person may see', async () => {
    window.history.replaceState({}, '', `/app/projects/${P}`)
    sessionStorage.clear()
    server({ ...base, [`GET /api/projects/${P}`]: [200, { ...project, budget_minor: 100000, give_online: true,
      money: { given_minor: 70000, income_minor: 0, spent_minor: 120000, waiting_minor: 5000 }, money_lists: { gifts: true, entries: false } }] })
    render(<App />)
    expect(await screen.findByText('Given towards it')).toBeTruthy()
    expect(screen.getByText('Over by GHS 200.00')).toBeTruthy()
    expect(screen.getByText('GHS 50.00')).toBeTruthy() // waiting for approval
    expect(screen.getByText('70%')).toBeTruthy()
    expect(screen.getByText('Offered on the giving page')).toBeTruthy()
    expect(screen.getByRole('button', { name: 'See the gifts' })).toBeTruthy()
    expect(screen.queryByRole('button', { name: 'See the cash book entries' })).toBeNull()
  })

  it('offers the projects of the place the money is recorded at, and nothing when there are none', async () => {
    server({ 'GET /api/projects/towards?unit_id=a1': [200, { data: [{ id: P, number: 'GCI-PJ000001', name: 'New chapel roof' }] }],
      'GET /api/projects/towards?unit_id=a2': [200, { data: [] }] })
    const picked: string[] = []
    const { rerender, container } = render(<TowardsProject unitId="a1" value="" onChange={(v) => picked.push(v)} />)
    const box = await screen.findByLabelText('Towards a project')
    fireEvent.change(box, { target: { value: P } })
    expect(picked).toEqual([P])
    rerender(<TowardsProject unitId="a2" value={P} onChange={(v) => picked.push(v)} />)
    // A project of the other place is forgotten. The forgetting happens in an effect after the box goes, so wait
    // for it rather than for the box (checking right after the box went failed about one run in seven).
    await waitFor(() => expect(picked.at(-1)).toBe(''))
    expect(container.querySelector('select')).toBeNull()
  })

  it('keeps a project already chosen while the list is still on its way', async () => {
    let answer: (r: Response) => void = () => {}
    vi.stubGlobal('fetch', vi.fn(() => new Promise<Response>((resolve) => { answer = resolve })))
    const picked: string[] = []
    render(<TowardsProject unitId="a1" value={P} onChange={(v) => picked.push(v)} />)
    await new Promise((r) => setTimeout(r, 50))
    expect(picked).toEqual([]) // not forgotten before the list has come
    answer(new Response(JSON.stringify({ data: [{ id: P, number: 'GCI-PJ000001', name: 'New chapel roof' }] }), { status: 200 }))
    expect(await screen.findByLabelText('Towards a project')).toBeTruthy()
    expect(picked).toEqual([])
  })
})
