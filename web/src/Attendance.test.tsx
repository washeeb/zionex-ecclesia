import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from './App'

// Part 2b screens: the check-in desk (start today's service, check someone in by name) and the children's desk
// (check a child in, see the pick-up code, hand the child over with the code to someone on the list).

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

const me = { id: '1', name: 'Deacon Yaw', email: 'deacon@example.test', must_set_up_two_step: false, must_change_password: false, two_step: [], passkeys: 0, roles: [] }
const shell = { church: { name: 'Grace Chapel International', short_name: 'GCI', has_logo: false }, menu: { tabs: [], create: [] },
  prefs: { look: 'side', appearance: 'light', favourites: [], portal: null }, todo: { count: 0, url: '/todo' }, can_let_support_connect: false, idle_minutes: 0 }
const unit = { id: 'a1', name: 'Lamashegu Assembly' }
const SID = '0193b6e0-0000-7000-8000-0000000000aa'
const row = { id: SID, name: 'First service', held_on: '2026-12-13', starts_at: '08:00', status: 'open', unit, has_children: true, checked_in: 0, children: 0,
  first_timers: 0, headcount_adults: null, headcount_children: null, headcount: null }
const service = { ...row, closed_at: null, closed_by: null, attendees: [], children_in: [], can: { record: true, children: true } }

function signedIn(extra: Record<string, Reply | ((path: string) => Reply)>) {
  sessionStorage.clear()
  return server({
    'GET /api/public': [200, { installed: true, name: 'Grace Chapel International', short_name: 'GCI', has_logo: false, product: 'ZionEX Zoe' }],
    'GET /auth/me': [200, me],
    'GET /api/account/access': [200, { permissions: ['members.view', 'attendance.record'], church_wide: [], rank: 0 }],
    'GET /api/licence': [200, { state: 'active', read_only: false, message: null, days_left: 300 }],
    'GET /api/notifications': [200, { unread: 0, items: [] }],
    'GET /api/shell': [200, shell],
    'GET /api/services/today': [200, { open: [], to_start: [{ id: 't1', name: 'First service', starts_at: '08:00', has_children: true, unit }], assemblies: [unit] }],
    'POST /api/services': [201, { id: SID }],
    [`GET /api/services/${SID}`]: [200, service],
    'GET /api/child-rooms': [200, [{ id: 'r1', name: 'Toddlers', min_age: 2, max_age: 4, capacity: 15, is_active: true, unit, can_change: true }]],
    ...extra,
  })
}

afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState({}, '', '/') })

describe('check-in', () => {
  it('starts today\'s service and checks someone in by name', async () => {
    window.history.replaceState({}, '', '/app/check-in')
    const sent = signedIn({
      [`GET /api/services/${SID}/people`]: [200, [{ id: 'm1', name: 'Ama Mensah', reference: 'M00001', phone: null, unit: unit.name, stage: 'Member', household: null, age: 36, checked_in: false }]],
      [`POST /api/services/${SID}/check-in`]: [201, { id: 'x', already: false, at: '2026-12-13T08:05:00Z', member: { id: 'm1', name: 'Ama Mensah', reference: 'M00001' } }],
    })
    render(<App />)
    fireEvent.click(await screen.findByRole('button', { name: 'Start' }))
    expect(await screen.findByRole('heading', { name: 'Check-in: First service' })).toBeTruthy()
    expect(sent.find((r) => r.method === 'POST' && r.path === '/api/services')?.body).toEqual({ service_time_id: 't1' })

    fireEvent.change(screen.getByRole('textbox', { name: /Find by name/ }), { target: { value: 'Ama' } })
    fireEvent.click(await screen.findByRole('button', { name: 'Check in' }, { timeout: 2000 }))
    expect(await screen.findByText(/is checked in/)).toBeTruthy()
    expect(sent.find((r) => r.path.endsWith('/check-in'))?.body).toEqual({ member_id: 'm1' })
  })
})

describe('children', () => {
  it('checks a child in with a pick-up code, then hands them over with the code to someone on the list', async () => {
    window.history.replaceState({}, '', '/app/children')
    vi.stubGlobal('print', vi.fn())
    const kojo = { id: 'k1', name: 'Kojo Mensah', first_name: 'Kojo', age: 3, allergies: 'Peanuts', care_notes: null, photo: null }
    const sent = signedIn({
      [`GET /api/services/${SID}/families`]: [200, [{ ...kojo, reference: 'M00002', unit: unit.name, has_photo: false, checked_in: false, household: 'Mensah family',
        suggested_room: 'r1', adults: [{ id: 'm1', name: 'Ama Mensah', email: true }] }]],
      [`POST /api/services/${SID}/children`]: [201, { code: 'K7P3', emailed_to: 'ama@example.test', email_error: null, labels: { service: 'First service, Sun 13 Dec 2026',
        assembly: unit.name, children: [{ name: 'Kojo Mensah', room: 'Toddlers', code: 'K7P3', allergies: 'Peanuts', at: '08:10' }],
        parent: { code: 'K7P3', brought_by: 'Ama Mensah', children: ['Kojo'] } } }],
      [`GET /api/services/${SID}/pickup`]: [200, [{ id: 'c1', status: 'in', at: '2026-12-13T08:10:00Z', collected_at: null, child: kojo, room: 'Toddlers',
        brought_by: 'Ama Mensah', brought_by_photo: null, collected_by_name: null, code_matched: null, wrong_codes: 0, service: null,
        collectors: [{ id: 'col1', name: 'Kwame Boateng', relationship: 'Uncle', phone: null, member_id: null, photo: '/api/child-collectors/col1/photo' }] }]],
      'POST /api/child-checkins/c1/collect': [200, { ok: true }],
    })
    render(<App />)
    fireEvent.click(await screen.findByRole('button', { name: 'Start' }))
    fireEvent.change(await screen.findByRole('textbox', { name: /parent's name/ }), { target: { value: 'Mensah' } })
    fireEvent.click(await screen.findByRole('checkbox', {}, { timeout: 2000 }))
    expect(screen.getByText(/Allergies: Peanuts/)).toBeTruthy()
    fireEvent.click(screen.getByRole('button', { name: 'Check in Kojo' }))
    expect(await screen.findByLabelText('Pick-up code K 7 P 3')).toBeTruthy()
    expect(screen.getByText(/e-mailed to ama@example.test/)).toBeTruthy()
    expect(sent.find((r) => r.path.endsWith('/children'))?.body).toEqual({ children: [{ member_id: 'k1', room_id: 'r1' }], brought_by_member_id: 'm1',
      brought_by_name: null, email_code: true })

    fireEvent.click(screen.getByRole('tab', { name: 'Pick up' }))
    fireEvent.change(screen.getByRole('textbox', { name: 'Pick-up code' }), { target: { value: 'k7p3' } })
    fireEvent.click(screen.getByRole('button', { name: 'Find' }))
    fireEvent.click(await screen.findByRole('button', { name: 'Hand over…' }))
    expect(await screen.findByAltText('Photo of Kwame Boateng')).toBeTruthy()
    // As a person does, focus is inside the dialog (with it outside, Fluent hides the dialog from a test's queries).
    ;(screen.getByLabelText(/Kwame Boateng \(Uncle\)/) as HTMLElement).focus()
    fireEvent.click(await screen.findByRole('button', { name: 'Hand over' }))
    await waitFor(() => expect(sent.find((r) => r.path.endsWith('/collect'))?.body).toEqual({ code: 'K7P3', collector: 'col1', other_name: null, reason: null }))
  })
})
