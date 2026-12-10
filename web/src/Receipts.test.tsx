import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from './App'

// Part 7d screens: sending receipts by themselves, the year's statements (and who could not get one).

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
  'GET /api/account/access': [200, { permissions: ['finance.view', 'finance.manage', 'giving.view', 'giving.record'], church_wide: [], rank: 0 }],
  'GET /api/licence': [200, { state: 'active', read_only: false, message: null, days_left: 300 }],
  'GET /api/notifications': [200, { unread: 0, items: [] }],
  'GET /api/shell': [200, shell],
  'GET /api/finance/options': [200, { currency: 'GHS', categories: [{ id: 'c1', name: 'Transport', kind: 'expense', is_active: true }, { id: 'c2', name: 'Rent received', kind: 'income', is_active: true }],
    accounts: [{ id: 'm1', name: 'Cash box', kind: 'cash', provider: null, number_end: null, is_active: true, unit: { id: 'a1', name: 'Lamashegu Assembly' }, balance_minor: 50000, can_manage: true }],
    account_kinds: { cash: 'Cash box', bank: 'Bank account', momo: 'Mobile-money wallet' }, methods: { cash: 'Cash', bank: 'Bank' }, kinds: { expense: 'Expense', income: 'Income' },
    see_at: [{ id: 'a1', name: 'Lamashegu Assembly', level: 'assembly', parent_id: null }], manage_at: [{ id: 'a1', name: 'Lamashegu Assembly', level: 'assembly', parent_id: null }],
    can_keep_rules: false, settings: { approval_over_minor: 20000, remit_percent: null, remit_to: null }, remit_to: { district: 'Its district' } }],
}

afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState({}, '', '/') })

const settings = { receipt_sms: false, receipt_email: false, sms_ready: true, can_change: true, can_send: true, places: [{ id: 'u1', name: 'Lamashegu Assembly' }] }

describe('receipts and statements', () => {
  it('switches on receipts by SMS and sends the year\'s statements, saying who could not get one', async () => {
    window.history.replaceState({}, '', '/app/receipts')
    sessionStorage.clear()
    const sent = server({ ...base, 'GET /api/receipt-settings': [200, settings], 'PUT /api/receipt-settings': [200, { ok: true }],
      'GET /api/receipts': [200, { rows: [], total: 0 }], 'POST /api/statements/send': [200, { queued: 12, skipped: { no_address: 3, refused: 1 } }] })
    render(<App />)
    fireEvent.click(await screen.findByLabelText('By SMS'))
    fireEvent.click(screen.getByRole('button', { name: 'Save' }))
    await waitFor(() => expect(sent.find((s) => s.method === 'PUT')?.body).toEqual({ receipt_sms: true, receipt_email: false }))
    fireEvent.click(screen.getByRole('button', { name: 'Send statements' }))
    expect(await screen.findByText(/12 statements on the way\. Not sent: 3 no number or address, 1 said no to messages\./)).toBeTruthy()
    expect(sent.find((s) => s.path === '/api/statements/send')?.body).toMatchObject({ channel: 'email', unit_id: null })
  })
})
