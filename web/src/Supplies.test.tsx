import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from './App'

// Part 9b screens: supplies, recording moves, and reversing one.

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

const S = '0190a000-0000-7000-8000-0000000000b1'
const supply = {
  id: S, name: 'Communion cups', measure: 'packs', location: 'Vestry', low_at: 5, note: null, is_active: true, unit: { id: 'a1', name: 'Lamashegu Assembly' },
  department: null, on_hand: 4, low: true,
  moves: [
    { id: 'm2', kind: 'used', quantity: -8, on: '2026-12-06', cost_minor: null, currency: null, party: 'First Sunday communion', reference: null, note: null, by: 'Owner', reverses_id: null, reversed: false, can_reverse: true },
    { id: 'm1', kind: 'received', quantity: 12, on: '2026-12-01', cost_minor: 24000, currency: 'GHS', party: 'Melcom', reference: 'INV-55', note: null, by: 'Owner', reverses_id: null, reversed: false, can_reverse: true },
  ],
  kinds: { received: 'Received', used: 'Used', counted: 'Count difference', reversal: 'Reversal' }, can: { manage: true },
}

afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState({}, '', '/') })

describe('supplies', () => {
  it('lists supplies with those running low marked', async () => {
    window.history.replaceState({}, '', '/app/supplies')
    sessionStorage.clear()
    server({ ...base, 'GET /api/supplies': [200, { rows: [supply, { ...supply, id: 'x', name: 'Offering envelopes', on_hand: 300, low_at: null, low: false }], can_add: true }] })
    render(<App />)
    expect(await screen.findByText('Communion cups')).toBeTruthy()
    expect(screen.getByText('Offering envelopes')).toBeTruthy()
    expect(screen.getAllByText('Running low').length).toBeGreaterThan(1) // the tab and the one badge
    expect(screen.getByRole('button', { name: 'Add a supply' })).toBeTruthy()
  })

  it('records a count: what was found on the shelf, with why it differs', async () => {
    window.history.replaceState({}, '', `/app/supplies/${S}`)
    sessionStorage.clear()
    const sent = server({ ...base, [`GET /api/supplies/${S}`]: [200, supply], [`POST /api/supplies/${S}/moves`]: [201, { id: 'm3', quantity: -1 }] })
    render(<App />)
    expect(await screen.findByText('packs on hand')).toBeTruthy()
    expect(screen.getByText('GHS 240.00')).toBeTruthy()
    expect(screen.getByText('-8')).toBeTruthy()
    fireEvent.click(screen.getByRole('button', { name: 'Count' }))
    expect(await screen.findByText(/The record says 4 packs/)).toBeTruthy()
    fireEvent.change(screen.getByLabelText(/Found \(packs\)/), { target: { value: '3' } })
    fireEvent.change(screen.getByLabelText('Why it differs, if it does'), { target: { value: 'One pack damp' } })
    fireEvent.click(await screen.findByText('Record it'))
    await waitFor(() => expect(sent.find((s) => s.method === 'POST')?.body).toMatchObject({ kind: 'counted', quantity: 3, note: 'One pack damp', cost_minor: null }))
  })

  it('reverses a move with the reason', async () => {
    window.history.replaceState({}, '', `/app/supplies/${S}`)
    sessionStorage.clear()
    const sent = server({ ...base, [`GET /api/supplies/${S}`]: [200, supply], 'POST /api/supply-moves/m2/reverse': [200, { ok: true }] })
    render(<App />)
    fireEvent.click((await screen.findAllByRole('button', { name: 'Reverse…' }))[0])
    const reason = await screen.findByRole('textbox')
    fireEvent.change(reason, { target: { value: 'Entered on the wrong supply' } })
    fireEvent.click(await screen.findByText('Reverse it'))
    await waitFor(() => expect(sent.find((s) => s.path === '/api/supply-moves/m2/reverse')?.body).toEqual({ reason: 'Entered on the wrong supply' }))
  })
})
