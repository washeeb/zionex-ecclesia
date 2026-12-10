import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from './App'

// Part 5b screens: a service plan (order of service, starting from last week's) and who serves that day.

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

const me = { id: '1', name: 'Pastor Esi', email: 'pastor@example.test', must_set_up_two_step: false, must_change_password: false, two_step: [], passkeys: 0, roles: [] }
const shell = { church: { name: 'Grace Chapel International', short_name: 'GCI', has_logo: false }, menu: { tabs: [], create: [] },
  prefs: { look: 'side', appearance: 'light', favourites: [], portal: null }, todo: { count: 0, url: '/todo' }, can_let_support_connect: false, idle_minutes: 0 }
const PID = '0193b6e0-0000-7000-8000-0000000000ff'
const plan = { id: PID, held_on: '2026-12-13', starts_at: '09:00', title: 'Sunday service', unit: { id: 'a1', name: 'Lamashegu Assembly' }, status: 'draft',
  theme: null, readings: null, notes: null, service_time_id: 't1', items: [], kinds: { song: 'Song', prayer: 'Prayer', sermon: 'Sermon' },
  serving: [{ id: 's1', rota: 'Ushers', rota_id: 'r1', member: 'Kofi Mensah', duty: 'Door', status: 'confirmed' }],
  previous: { id: 'p0', title: 'Sunday service', held_on: '2026-12-06' }, can: { manage: true } }

afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState({}, '', '/') })

describe('service plans', () => {
  it('starts the order of service from last week and shows who serves', async () => {
    window.history.replaceState({}, '', `/app/service-plans/${PID}`)
    sessionStorage.clear()
    const sent = server({
      'GET /api/public': [200, { installed: true, name: 'Grace Chapel International', short_name: 'GCI', has_logo: false, product: 'ZionEX Zoe' }],
      'GET /auth/me': [200, me],
      'GET /api/account/access': [200, { permissions: ['events.view', 'events.manage'], church_wide: [], rank: 0 }],
      'GET /api/licence': [200, { state: 'active', read_only: false, message: null, days_left: 300 }],
      'GET /api/notifications': [200, { unread: 0, items: [] }],
      'GET /api/shell': [200, shell],
      [`GET /api/service-plans/${PID}`]: [200, plan],
      [`POST /api/service-plans/${PID}/copy`]: [200, { ok: true }],
    })
    render(<App />)
    expect(await screen.findByRole('heading', { name: 'Sunday service' })).toBeTruthy()
    expect(screen.getByText('Ushers')).toBeTruthy()
    expect(screen.getByText(/Kofi Mensah/)).toBeTruthy()
    fireEvent.click(screen.getByRole('button', { name: /Start from Sunday service/ }))
    await vi.waitFor(() => expect(JSON.stringify(sent.find((r) => r.method === 'POST')?.body)).toBe(JSON.stringify({ from_id: 'p0' })))
  })
})
