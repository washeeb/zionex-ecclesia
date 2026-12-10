import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from './App'

// Part 2a screens: the members list (searched on the server), a person's page, and adding a first-timer, which warns
// about someone already recorded before adding.

type Reply = [number, unknown]

/** Answers fetch by method and path (the query is ignored unless a route names it); records what was sent. */
function server(routes: Record<string, Reply | ((path: string) => Reply)>) {
  const sent: { method: string; path: string; body: unknown }[] = []
  vi.stubGlobal('fetch', vi.fn(async (path: string, init: RequestInit) => {
    const method = init?.method ?? 'GET'
    sent.push({ method, path, body: init?.body ? JSON.parse(String(init.body)) : null })
    const r = routes[`${method} ${path}`] ?? routes[`${method} ${path.split('?')[0]}`]
    const [status, body] = typeof r === 'function' ? r(path) : r ?? [404, { message: 'Not found' }]
    return new Response(JSON.stringify(body), { status })
  }))
  return sent
}

const me = { id: '1', name: 'Rev. Owner', email: 'owner@example.test', must_set_up_two_step: false, must_change_password: false, two_step: ['app'],
  passkeys: 0, roles: [] }
const menu = { tabs: [{ label: 'People', icon: 'staff', sections: [{ label: 'People', groups: [{ label: 'Members', items: [{ label: 'Members', url: '/members', words: [] }] }] }] }], create: [] }
const shell = { church: { name: 'Grace Chapel International', short_name: 'GCI', has_logo: false }, menu,
  prefs: { look: 'side', appearance: 'light', favourites: [], portal: null }, todo: { count: 0, url: '/todo' }, can_let_support_connect: false, idle_minutes: 0 }
const stages = [{ id: 's1', key: 'first_timer', name: 'First-timer', is_active: true }, { id: 's4', key: 'member', name: 'Member', is_active: true }]
const choices = {
  assemblies: [{ id: 'a1', name: 'Lamashegu Assembly', is_active: true, can_add: true }], places: [], stages,
  statuses: { active: 'Active', moved_away: 'Moved away', died: 'Died', left: 'Left the church', erased: 'Erased on request' },
  genders: { female: 'Female', male: 'Male' }, marital: { single: 'Single' }, household_roles: { head: 'Head', child: 'Child' },
  consents: [{ key: 'records', label: 'Church records', what: 'Keep their details.' }], consent_how: { form: 'Signed form' }, follow_up_kinds: { call: 'Call' },
  can_manage_stages: true,
}
const ama = { id: '0193b6e0-0000-7000-8000-000000000001', reference: 'M00001', name: 'Ama Mensah', first_name: 'Ama', last_name: 'Mensah', other_names: null,
  gender: 'female', date_of_birth: null, phone: '024 123 4567', email: null, unit: { id: 'a1', name: 'Lamashegu Assembly' }, stage: stages[1],
  household: null, status: 'active', status_on: null, first_visit_on: null }
const full = { ...ama, address: null, occupation: null, marital_status: null, invited_by: null, erased_at: null, created_at: null, household_detail: null,
  housemates: [], milestones: [{ stage: 'Member', on: '2020-01-12', by: 'Rev. Owner' }],
  consents: [{ purpose: 'records', label: 'Church records', granted: true, how: 'form', on: '2026-12-10T10:00:00Z' }], consent_history: [], follow_ups: [],
  allergies: null, care_notes: null, photo: null, has_card: false, is_child: false, collectors: [], attendance: [], care: null, groups: [], ministries: [],
  can: { change: true, erase: false, card: true, collectors: false, care: false } }

function signedIn(extra: Record<string, Reply | ((path: string) => Reply)> = {}) {
  return server({
    'GET /api/public': [200, { installed: true, name: 'Grace Chapel International', short_name: 'GCI', has_logo: false, product: 'ZionEX Zoe' }],
    'GET /auth/me': [200, me],
    'GET /api/account/access': [200, { permissions: ['members.view', 'members.manage'], church_wide: ['members.view', 'members.manage'], rank: 90 }],
    'GET /api/licence': [200, { state: 'active', read_only: false, message: null, days_left: 300 }],
    'GET /api/notifications': [200, { unread: 0, items: [] }],
    'GET /api/shell': [200, shell],
    'GET /api/members/choices': [200, choices],
    'GET /api/members': (path) => [200, { rows: path.includes('q=zzz') ? [] : [ama], total: path.includes('q=zzz') ? 0 : 1, page: 1, per_page: 50 }],
    [`GET /api/members/${ama.id}`]: [200, full],
    ...extra,
  })
}

afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState({}, '', '/') })

describe('members', () => {
  it('lists members, searches on the server, and opens a person', async () => {
    window.history.replaceState({}, '', '/app/members')
    const sent = signedIn()
    render(<App />)
    expect(await screen.findByText('Ama Mensah')).toBeTruthy()
    fireEvent.change(screen.getByPlaceholderText(/Search by name/), { target: { value: 'zzz' } })
    expect(await screen.findByText('Nobody matches the search or filters.', {}, { timeout: 2000 })).toBeTruthy()
    expect(sent.some((r) => r.path.startsWith('/api/members?') && r.path.includes('q=zzz'))).toBe(true)

    fireEvent.change(screen.getByPlaceholderText(/Search by name/), { target: { value: '' } })
    fireEvent.click(await screen.findByText('Ama Mensah', {}, { timeout: 2000 }))
    expect(await screen.findByRole('heading', { name: 'Ama Mensah' })).toBeTruthy()
    expect(screen.getByText(/M00001 · Lamashegu Assembly/)).toBeTruthy()
    expect(screen.getByText('Given')).toBeTruthy()
  })

  it('warns about someone already recorded before adding a first-timer, then adds on the second press', async () => {
    window.history.replaceState({}, '', '/app/members?new=visitor')
    const sent = signedIn({
      'GET /api/members/similar': [200, [ama]],
      'GET /api/households': [200, []],
      'GET /api/follow-ups/assignees': [200, [{ id: '1', name: 'Rev. Owner' }]],
      'POST /api/members': [201, { ...full, id: '0193b6e0-0000-7000-8000-000000000002', reference: 'M00002', name: 'Ama Mensah' }],
      'GET /api/members/0193b6e0-0000-7000-8000-000000000002': [200, { ...full, id: '0193b6e0-0000-7000-8000-000000000002', reference: 'M00002' }],
    })
    render(<App />)
    // Type as a person does, with focus in the box: the dialog keeps focus inside it, and Fluent hides the rest of
    // the page from screen readers (with focus left outside, a test would see the dialog hidden instead).
    const type = (box: HTMLElement, value: string) => { box.focus(); fireEvent.change(box, { target: { value } }) }
    type(await screen.findByRole('textbox', { name: /First name/ }), 'Ama')
    type(screen.getByRole('textbox', { name: /Last name/ }), 'Mensah')
    fireEvent.click(await screen.findByRole('button', { name: 'Add' }))
    expect(await screen.findByText(/Someone like this is already recorded/)).toBeTruthy()
    expect(sent.some((r) => r.method === 'POST')).toBe(false)

    fireEvent.click(await screen.findByRole('button', { name: 'Add' }))
    await waitFor(() => expect(sent.some((r) => r.method === 'POST' && r.path === '/api/members')).toBe(true))
    const body = sent.find((r) => r.method === 'POST')!.body as Record<string, unknown>
    expect(body).toMatchObject({ first_name: 'Ama', last_name: 'Mensah', unit_id: 'a1', stage_id: 's1', follow_up: { kind: 'call', assigned_to: null } })
    expect(await screen.findByText(/M00002 · Lamashegu Assembly/)).toBeTruthy()
  })
})
