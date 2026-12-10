import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from './App'

// Part 4 screens: a group's page (who is in it, the register).

type Reply = [number, unknown]

function server(routes: Record<string, Reply | ((path: string) => Reply)>) {
  const sent: { method: string; path: string; body: unknown }[] = []
  vi.stubGlobal('fetch', vi.fn(async (path: string, init: RequestInit) => {
    const method = init?.method ?? 'GET'
    sent.push({ method, path, body: init?.body && typeof init.body === 'string' ? JSON.parse(init.body) : null })
    const r = routes[`${method} ${path}`] ?? routes[`${method} ${path.split('?')[0]}`]
    const [status, body] = typeof r === 'function' ? r(path) : r ?? [404, { message: 'Not found' }]
    return new Response(JSON.stringify(body), { status })
  }))
  return sent
}

const me = { id: '1', name: 'Leader Ama', email: 'leader@example.test', must_set_up_two_step: false, must_change_password: false, two_step: [], passkeys: 0, roles: [] }
const shell = { church: { name: 'Grace Chapel International', short_name: 'GCI', has_logo: false }, menu: { tabs: [], create: [] },
  prefs: { look: 'side', appearance: 'light', favourites: [], portal: null }, todo: { count: 0, url: '/todo' }, can_let_support_connect: false, idle_minutes: 0 }
const GID = '0193b6e0-0000-7000-8000-0000000000dd'
const person = (id: string, name: string, role = 'member') => ({ id: `gm-${id}`, member: { id, name, reference: 'M00001', phone: null, unit: 'Lamashegu Assembly' },
  role, role_label: role === 'leader' ? 'Leader' : 'Member', joined_on: '2026-12-01', left_on: null, present: 0, last_seen: null })
const group = { id: GID, name: 'Youth cell A', kind: 'cell', kind_label: 'Home cell', is_active: true, unit: { id: 'a1', name: 'Lamashegu Assembly' },
  department: { id: 'd1', name: 'Youth' }, members: [person('m1', 'Ama Mensah', 'leader'), person('m2', 'Kofi Mensah')], former: [], meetings: [], rate_of: 0,
  roles: { leader: 'Leader', assistant: 'Assistant leader', secretary: 'Secretary', member: 'Member' }, can: { manage: false, record: true } }

afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState({}, '', '/') })

describe('groups', () => {
  it('takes the register for a group meeting', async () => {
    window.history.replaceState({}, '', `/app/groups/${GID}`)
    sessionStorage.clear()
    const sent = server({
      'GET /api/public': [200, { installed: true, name: 'Grace Chapel International', short_name: 'GCI', has_logo: false, product: 'ZionEX Zoe' }],
      'GET /auth/me': [200, me],
      'GET /api/account/access': [200, { permissions: ['groups.view', 'members.view', 'attendance.record'], church_wide: [], rank: 0 }],
      'GET /api/licence': [200, { state: 'active', read_only: false, message: null, days_left: 300 }],
      'GET /api/notifications': [200, { unread: 0, items: [] }],
      'GET /api/shell': [200, shell],
      [`GET /api/groups/${GID}`]: [200, group],
      [`GET /api/groups/${GID}/register`]: [200, { held_on: '2026-12-10', topic: null, visitors: 0, recorded: false, present: [],
        people: [{ id: 'm1', name: 'Ama Mensah' }, { id: 'm2', name: 'Kofi Mensah' }] }],
      [`POST /api/groups/${GID}/meetings`]: [200, { id: 'x' }],
    })
    render(<App />)
    expect(await screen.findByRole('heading', { name: 'Youth cell A' })).toBeTruthy()
    expect(screen.queryByRole('button', { name: 'Add someone' })).toBeNull()
    fireEvent.click(screen.getByRole('button', { name: 'Take the register' }))
    await screen.findByLabelText('Kofi Mensah')
    const kofi = screen.getByLabelText('Kofi Mensah')
    kofi.focus()
    fireEvent.click(kofi)
    fireEvent.click(screen.getByRole('button', { name: 'Save the register' }))
    await waitFor(() => expect(JSON.stringify(sent.find((r) => r.method === 'POST' && r.path === `/api/groups/${GID}/meetings`)?.body)).toBe(JSON.stringify({ held_on: new Date().toLocaleDateString('en-CA'), topic: null, visitors: 0, present: ['m2'] })))
  })
})
