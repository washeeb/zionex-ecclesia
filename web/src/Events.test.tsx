import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from './App'

// Part 5a screens: an event's page (tickets, registering someone, the door code).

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
const EID = '0193b6e0-0000-7000-8000-0000000000ee'
const event = { id: EID, title: 'Youth camp', unit: { id: 'a1', name: 'Lamashegu Assembly' }, venue: 'Church hall', starts_at: '2026-12-19T09:00:00+00:00',
  ends_at: null, status: 'published', registration: true, capacity: 100, waitlist: false, description: null, registration_closes_at: null, cancel_reason: null,
  tickets: [{ id: 't1', name: 'General', price_minor: 0, currency: 'GHS', capacity: null, is_active: true, taken: 0 },
    { id: 't2', name: 'With meals', price_minor: 5000, currency: 'GHS', capacity: null, is_active: true, taken: 0 }],
  figures: { confirmed: 0, waiting: 0, checked_in: 0, paid_minor: 0, unpaid: 0, to_refund: 0 }, paid_by: { cash: 'Cash', momo: 'Mobile money', other: 'Other' },
  can: { manage: false, checkin: true, register: true } }

afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState({}, '', '/') })

describe('events', () => {
  it('registers someone who is not a member and shows their door code', async () => {
    window.history.replaceState({}, '', `/app/events/${EID}`)
    sessionStorage.clear()
    const sent = server({
      'GET /api/public': [200, { installed: true, name: 'Grace Chapel International', short_name: 'GCI', has_logo: false, product: 'ZionEX Zoe' }],
      'GET /auth/me': [200, me],
      'GET /api/account/access': [200, { permissions: ['events.view', 'events.checkin', 'members.view'], church_wide: [], rank: 0 }],
      'GET /api/licence': [200, { state: 'active', read_only: false, message: null, days_left: 300 }],
      'GET /api/notifications': [200, { unread: 0, items: [] }],
      'GET /api/shell': [200, shell],
      [`GET /api/events/${EID}`]: [200, event],
      [`GET /api/events/${EID}/registrations`]: [200, { rows: [], total: 0 }],
      [`POST /api/events/${EID}/registrations`]: [201, { id: 'r1', reference: 'E0001', code: 'KXT4MP', name: 'Kwame Visitor', member_id: null, phone: '0240000001',
        email: null, ticket: { id: 't2', name: 'With meals' }, seats: 2, status: 'confirmed', amount_minor: 10000, currency: 'GHS', paid_at: null, paid_by: null,
        payment_ref: null, receipt_no: null, refunded_at: null, checked_in_at: null, registered_at: '2026-12-10T10:00:00+00:00' }],
    })
    render(<App />)
    expect(await screen.findByRole('heading', { name: 'Youth camp' })).toBeTruthy()
    expect(screen.queryByRole('button', { name: 'Publish' })).toBeNull()
    fireEvent.click(screen.getByRole('button', { name: 'Register someone' }))
    fireEvent.change(await screen.findByRole('combobox', { name: /^Ticket/ }), { target: { value: 't2' } })
    fireEvent.change(screen.getByLabelText('Seats'), { target: { value: '2' } })
    expect(screen.getByText('Total GHS 100.00')).toBeTruthy()
    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Kwame Visitor' } })
    fireEvent.change(screen.getByLabelText('Phone'), { target: { value: '0240000001' } })
    // jsdom does not move focus into the dialog, so its focus trap hides it from queries; a click focuses the button first.
    const submit = screen.getByText('Register', { selector: 'button' })
    submit.focus()
    fireEvent.click(submit)
    expect(await screen.findByText('KXT4MP')).toBeTruthy()
    expect(screen.getByText('GHS 100.00')).toBeTruthy()
    expect(JSON.stringify(sent.find((r) => r.method === 'POST')?.body))
      .toBe(JSON.stringify({ ticket_id: 't2', seats: 2, name: 'Kwame Visitor', phone: '0240000001', email: '' }))
  })
})
