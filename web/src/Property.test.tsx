import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from './App'

// Part 9a screens: one item of property, lending it, and the items lent out.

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

const A = '0190a000-0000-7000-8000-0000000000a1'
const asset = {
  id: A, number: 'GCI-AS000001', name: 'Yamaha keyboard', kind: 'instrument', status: 'in_use', condition: 'fair', unit: { id: 'a1', name: 'Lamashegu Assembly' },
  department: null, keeper: { id: '1', name: 'Deacon Kofi' }, serial_no: 'YK-123', location: 'Main hall', bought_on: '2025-06-01', cost_minor: 850000, currency: 'GHS',
  loan: null, description: null, supplier: 'Melcom', disposed_on: null, disposed_how: null, disposed_for_minor: null, disposed_reason: null, loans: [],
  history: [{ what: 'added', note: 'Added to the register, kept by Deacon Kofi.', by: 'Owner', at: '2026-12-01T10:00:00Z' }],
  kinds: { instrument: 'Musical instrument' }, conditions: {}, disposals: { sold: 'Sold', scrapped: 'Scrapped' }, can: { manage: false, report: true },
  book_minor: 425000, life_years: 8, photo: null, bought_in_accounts: true, sold_in_accounts: false, money: null,
}

afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState({}, '', '/') })

describe('property', () => {
  it('lets the keeper say how an item is, and nothing else', async () => {
    window.history.replaceState({}, '', `/app/property/${A}`)
    sessionStorage.clear()
    const sent = server({ ...base, [`GET /api/property/${A}`]: [200, asset], [`POST /api/property/${A}/condition`]: [200, { ok: true }] })
    render(<App />)
    expect(await screen.findByText('GCI-AS000001 · Musical instrument · Lamashegu Assembly')).toBeTruthy()
    expect(screen.getByText('GHS 8,500.00')).toBeTruthy()
    expect(screen.getByText('Added to the register, kept by Deacon Kofi.')).toBeTruthy()
    expect(screen.queryByRole('button', { name: 'Lend it' })).toBeNull()
    expect(screen.queryByRole('button', { name: 'Let it go' })).toBeNull()
    fireEvent.click(screen.getByRole('button', { name: 'Say how it is' }))
    fireEvent.change(await screen.findByLabelText('Condition'), { target: { value: 'poor' } })
    fireEvent.change(screen.getByLabelText('Note'), { target: { value: 'Two keys stick' } })
    fireEvent.click(await screen.findByText('Save'))
    await waitFor(() => expect(sent.find((s) => s.path === `/api/property/${A}/condition`)?.body).toEqual({ condition: 'poor', note: 'Two keys stick' }))
  })

  it('lends an item to a member found by name', async () => {
    window.history.replaceState({}, '', `/app/property/${A}`)
    sessionStorage.clear()
    const sent = server({ ...base, [`GET /api/property/${A}`]: [200, { ...asset, can: { manage: true, report: true } }],
      'GET /api/members': [200, { rows: [{ id: 'm1', name: 'Ama Mensah', reference: 'GCI-M00001', phone: '0244000000', unit: { id: 'a1', name: 'Lamashegu Assembly' } }] }],
      [`POST /api/property/${A}/lend`]: [201, { id: 'l1' }] })
    render(<App />)
    fireEvent.click(await screen.findByRole('button', { name: 'Lend it' }))
    fireEvent.change(await screen.findByPlaceholderText('Name, number or phone'), { target: { value: 'Ama' } })
    fireEvent.click(await screen.findByText('Choose'))
    fireEvent.change(screen.getByLabelText('Due back'), { target: { value: '2099-01-10' } })
    // The dialog's own button (the page's "Lend it" stays behind the dialog).
    fireEvent.click(screen.getAllByText('Lend it').at(-1)!)
    await waitFor(() => expect(sent.find((s) => s.path === `/api/property/${A}/lend`)?.body).toMatchObject({ member_id: 'm1', borrower_name: null,
      phone: '0244000000', due_on: '2099-01-10' }))
  })

  it('lists what is lent out, with the late ones marked', async () => {
    window.history.replaceState({}, '', '/app/property-loans')
    sessionStorage.clear()
    server({ ...base, 'GET /api/property/loans': [200, { rows: [{ id: 'l1', borrower: 'Ama Mensah', member_id: 'm1', phone: null, out_on: '2026-11-01',
      due_on: '2026-11-08', returned_on: null, returned_condition: null, note: null, late: true, asset: { id: A, number: 'GCI-AS000001', name: 'Yamaha keyboard', place: 'Lamashegu Assembly' } }] }] })
    render(<App />)
    expect(await screen.findByText('Yamaha keyboard')).toBeTruthy()
    expect(screen.getByText('Ama Mensah')).toBeTruthy()
    expect(screen.getByText('Late')).toBeTruthy()
  })
})

describe('property: moving it and its value', () => {
  it('shows the book value and moves an item to another place', async () => {
    window.history.replaceState({}, '', `/app/property/${A}`)
    sessionStorage.clear()
    const sent = server({ ...base, [`GET /api/property/${A}`]: [200, { ...asset, can: { manage: true, report: true } }],
      'GET /api/property/options': [200, { places: [{ unit_id: 'a1', name: 'Lamashegu Assembly', department_id: null, department: null },
        { unit_id: 'b1', name: 'Bolgatanga Assembly', department_id: null, department: null }], kinds: {}, conditions: {}, disposals: {}, currency: 'GHS', staff: [], money: null }],
      [`POST /api/property/${A}/move`]: [200, { ok: true }] })
    render(<App />)
    expect(await screen.findByText('GHS 4,250.00')).toBeTruthy()
    expect(screen.getByText('Written down over 8 years')).toBeTruthy()
    expect(screen.getByText('In the accounts')).toBeTruthy()
    expect(screen.getByRole('button', { name: 'Add photo' })).toBeTruthy()
    fireEvent.click(screen.getByRole('button', { name: 'Move it' }))
    expect(await screen.findByText('Bolgatanga Assembly')).toBeTruthy()
    fireEvent.change(screen.getByLabelText('Kept at there'), { target: { value: 'Choir stand' } })
    fireEvent.click(screen.getAllByText('Move it').at(-1)!)
    await waitFor(() => expect(sent.find((x) => x.path === `/api/property/${A}/move`)?.body).toEqual({ unit_id: 'b1', department_id: null, location: 'Choir stand', note: null }))
  })
})
