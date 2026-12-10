import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from './App'

// Part 7a screens: recording a gift (the amount in minor units, a reference for mobile money) and the counting sheet.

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

const me = { id: '1', name: 'Treasurer Esi', email: 'esi@example.test', must_set_up_two_step: false, must_change_password: false, two_step: [], passkeys: 0, roles: [] }
const shell = { church: { name: 'Grace Chapel International', short_name: 'GCI', has_logo: false }, menu: { tabs: [], create: [] },
  prefs: { look: 'side', appearance: 'light', favourites: [], portal: null }, todo: { count: 0, url: '/todo' }, can_let_support_connect: false, idle_minutes: 0 }
const base: Record<string, Reply> = {
  'GET /api/public': [200, { installed: true, name: 'Grace Chapel International', short_name: 'GCI', has_logo: false, product: 'ZionEX Zoe' }],
  'GET /auth/me': [200, me],
  'GET /api/account/access': [200, { permissions: ['giving.view', 'giving.record'], church_wide: [], rank: 0 }],
  'GET /api/licence': [200, { state: 'active', read_only: false, message: null, days_left: 300 }],
  'GET /api/notifications': [200, { unread: 0, items: [] }],
  'GET /api/shell': [200, shell],
  'GET /api/giving/options': [200, { funds: [{ id: 'f1', name: 'Tithe', kind: 'tithe', is_active: true }, { id: 'f2', name: 'Offering', kind: 'offering', is_active: true }],
    kinds: { tithe: 'Tithe', offering: 'Offering' }, methods: { cash: 'Cash', momo: 'Mobile money' }, currency: 'GHS', cash: [5000, 1000, 50],
    record_at: [{ id: 'a1', name: 'Lamashegu Assembly', level: 'assembly' }], see_at: [{ id: 'a1', name: 'Lamashegu Assembly', level: 'assembly' }], can_keep_funds: false }],
}
const CID = '0193b6e0-0000-7000-8000-0000000000cc'

afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState({}, '', '/') })

describe('giving', () => {
  it('records an anonymous mobile-money gift with its reference, in minor units', async () => {
    window.history.replaceState({}, '', '/app/giving')
    sessionStorage.clear()
    const sent = server({ ...base,
      'GET /api/giving': [200, { rows: [], total: 0, sum_minor: 0 }],
      'POST /api/giving': [201, { id: 'g1', receipt_no: null }],
      'GET /api/giving/g1': [200, { id: 'g1', given_on: '2026-12-10', giver: 'Anonymous', member: null, fund: { id: 'f2', name: 'Offering' }, unit: { id: 'a1', name: 'Lamashegu Assembly' },
        amount_minor: 125050, currency: 'GHS', method: 'momo', reference: 'MP1', receipt_no: null, note: null, reverses_id: null, count_id: null, pledge_id: null, by: 'Treasurer Esi',
        can_reverse: true, church: 'Grace Chapel International' }],
    })
    render(<App />)
    fireEvent.click(await screen.findByRole('button', { name: 'Record a gift' }))
    const anon = await screen.findByLabelText('Anonymous')
    anon.focus()
    fireEvent.click(anon)
    fireEvent.change(screen.getByLabelText(/^Fund/), { target: { value: 'f2' } })
    fireEvent.change(screen.getByLabelText(/^Amount/), { target: { value: '1,250.50' } })
    fireEvent.change(screen.getByLabelText('How'), { target: { value: 'momo' } })
    fireEvent.change(await screen.findByLabelText(/^Mobile-money transaction ID/), { target: { value: 'MP1' } })
    fireEvent.click(await screen.findByRole('button', { name: 'Record it' }))
    await waitFor(() => expect(sent.find((s) => s.method === 'POST')?.body).toMatchObject({ unit_id: 'a1', fund_id: 'f2', amount_minor: 125050, method: 'momo',
      reference: 'MP1', member_id: null, giver_name: null }))
    expect(await screen.findByText(/Reverse/)).toBeTruthy()
  })

  it('does not let a gift "from a member" go in as anonymous when no member is chosen', async () => {
    window.history.replaceState({}, '', '/app/giving')
    sessionStorage.clear()
    const sent = server({ ...base, 'GET /api/giving': [200, { rows: [], total: 0, sum_minor: 0 }], 'POST /api/giving': [201, { id: 'g1' }],
      'GET /api/giving/people': [200, { rows: [{ id: 'm1', name: 'Ama Mensah', number: 'M00001', unit: 'Lamashegu Assembly' }] }] })
    render(<App />)
    fireEvent.click(await screen.findByRole('button', { name: 'Record a gift' }))
    // A name typed in the search but never chosen from the list.
    const search = await screen.findByPlaceholderText('Name, number or phone')
    search.focus()
    fireEvent.change(search, { target: { value: 'Ama' } })
    const amount = screen.getByLabelText(/^Amount/)
    amount.focus()
    fireEvent.change(amount, { target: { value: '50' } })
    fireEvent.click(screen.getByRole('button', { name: 'Record it' }))
    expect(await screen.findByText('Choose the member, or pick "Anonymous".')).toBeTruthy()
    expect(sent.some((s) => s.method === 'POST')).toBe(false)
  })

  it('adds up the notes and coins and says when they differ from the funds', async () => {
    window.history.replaceState({}, '', `/app/offering-counts/${CID}`)
    sessionStorage.clear()
    server({ ...base,
      [`GET /api/offering-counts/${CID}`]: [200, { id: CID, unit: { id: 'a1', name: 'Lamashegu Assembly' }, counted_on: '2026-12-06', service: 'First service', currency: 'GHS',
        notes_coins: null, lines: [], total_minor: 0, status: 'open', counted_by: 'Treasurer Esi', confirmed_by: null, confirmed_at: null, note: null, cancel_reason: null,
        can_edit: true, can_confirm: false }],
    })
    render(<App />)
    fireEvent.change(await screen.findByLabelText('How many 50'), { target: { value: '2' } })
    fireEvent.change(screen.getByLabelText('How many 0.50'), { target: { value: '4' } })
    expect(await screen.findByText('Cash counted: GHS 102.00')).toBeTruthy()
    fireEvent.change(screen.getByLabelText('Offering'), { target: { value: '100' } })
    expect(await screen.findByText(/differ by GHS 2.00/)).toBeTruthy()
    fireEvent.change(screen.getByLabelText('Tithe'), { target: { value: '2' } })
    await waitFor(() => expect(screen.queryByText(/differ by/)).toBeNull())
  })
})
