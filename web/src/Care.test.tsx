import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from './App'

// Part 3 screens: a care case (the need, carers, logging a visit) and prayer requests ("I prayed", anonymous names).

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
const CID = '0193b6e0-0000-7000-8000-0000000000cc'
const kase = { id: CID, reference: 'C00001', person: 'Ama Mensah', member_id: 'm1', unit: 'Lamashegu Assembly', unit_id: 'a1', kind: 'bereavement',
  kind_label: 'Bereavement', urgent: true, confidential: false, status: 'open', next_contact_on: '2026-12-12', overdue: false, carers: ['Pastor Esi'],
  opened_on: '2026-12-10', summary: 'Lost her father on Monday.', person_phone: null, member: { id: 'm1', reference: 'M00001', phone: '024 123 4567', linked: true },
  raised_by: 'Pastor Esi', raised_on: '2026-12-10', outcome: null, closed_at: null,
  notes: [{ id: 'n1', kind: 'visit', kind_label: 'Home visit', happened_on: '2026-12-10', body: 'Prayed with the family.', by: 'Pastor Esi', at: null }],
  carer_rows: [{ id: 'cc1', user_id: '1', name: 'Pastor Esi', since: '2026-12-10', me: true }], can: { work: true, manage: true, carer: true } }
const options = { kinds: { bereavement: 'Bereavement', sickness: 'Sickness' }, note_kinds: { visit: 'Home visit', call: 'Phone call' },
  assemblies: [{ id: 'a1', name: 'Lamashegu Assembly', manage: true }] }

function signedIn(extra: Record<string, Reply | ((path: string) => Reply)>) {
  sessionStorage.clear()
  return server({
    'GET /api/public': [200, { installed: true, name: 'Grace Chapel International', short_name: 'GCI', has_logo: false, product: 'ZionEX Zoe' }],
    'GET /auth/me': [200, me],
    'GET /api/account/access': [200, { permissions: ['members.view', 'care.view', 'care.manage'], church_wide: [], rank: 0 }],
    'GET /api/licence': [200, { state: 'active', read_only: false, message: null, days_left: 300 }],
    'GET /api/notifications': [200, { unread: 0, items: [] }],
    'GET /api/shell': [200, shell],
    'GET /api/care-cases/options': [200, options],
    ...extra,
  })
}

afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState({}, '', '/') })

describe('care', () => {
  it('shows a case with its notes and logs a visit', async () => {
    window.history.replaceState({}, '', `/app/care/${CID}`)
    const sent = signedIn({ [`GET /api/care-cases/${CID}`]: [200, kase], [`POST /api/care-cases/${CID}/notes`]: [201, { ok: true }] })
    render(<App />)
    expect(await screen.findByRole('heading', { name: 'C00001: Ama Mensah' })).toBeTruthy()
    expect(screen.getByText('Lost her father on Monday.')).toBeTruthy()
    expect(screen.getByText('Prayed with the family.')).toBeTruthy()
    fireEvent.click(screen.getByRole('button', { name: 'Log a visit or call' }))
    const what = await screen.findByLabelText(/What happened/)
    what.focus()
    fireEvent.change(what, { target: { value: 'Called; the funeral is on the 20th.' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save' }))
    await waitFor(() => expect(sent.find((r) => r.method === 'POST' && r.path === `/api/care-cases/${CID}/notes`)?.body)
      .toMatchObject({ kind: 'visit', body: 'Called; the funeral is on the 20th.', next_contact_on: '2026-12-12' }))
  })
})

describe('prayer', () => {
  it('hides an anonymous name and records "I prayed"', async () => {
    window.history.replaceState({}, '', '/app/prayer')
    const p = { id: 'p1', on: '2026-12-10', unit: 'Lamashegu Assembly', person: 'Anonymous', anonymous: true, member_id: null, request: 'A new job.',
      sharing: 'chain', sharing_label: 'A prayer chain', chain: 'Intercessors', status: 'open', testimony: null, answered_on: null, received_by: null,
      prayed: 0, i_prayed: null, care_case_id: null, can: { look: false, case: false } }
    const sent = signedIn({
      'GET /api/prayer-requests/options': [200, { sharing: { pastors: 'The pastors only' }, places: [], my_chains: [], manage: false }],
      'GET /api/prayer-requests': [200, { rows: [p], total: 1, page: 1, per_page: 25 }],
      'POST /api/prayer-requests/p1/prayed': [200, { ok: true }],
    })
    render(<App />)
    expect(await screen.findByText('A new job.')).toBeTruthy()
    expect(screen.getByText('Anonymous')).toBeTruthy()
    expect(screen.queryByRole('button', { name: 'Answered' })).toBeNull()
    fireEvent.click(screen.getByRole('button', { name: 'I prayed' }))
    await waitFor(() => expect(sent.some((r) => r.method === 'POST' && r.path === '/api/prayer-requests/p1/prayed')).toBe(true))
  })
})
