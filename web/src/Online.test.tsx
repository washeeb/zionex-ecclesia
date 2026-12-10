import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from './App'

// Part 7c screens: payment settings (keys never shown back, a blank key keeps the saved one) and the list of online payments.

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

const settings = { provider: 'paystack', giving_open: false, events_open: false, ready: true,
  providers: { hubtel: 'Hubtel', paystack: 'Paystack', flutterwave: 'Flutterwave', custom: 'Our own payment gateway' },
  keys: { paystack: { secret_key: 'Secret key' }, hubtel: { api_id: 'API ID', api_key: 'API key', merchant_account: 'Merchant account number (POS sales ID)' } },
  saved: { secret_key: true }, plain: {}, giving_page: 'https://church.example.test/give', notice_url: 'https://church.example.test/payments/notice/paystack', https: true }

describe('paying online', () => {
  it('keeps a saved key unless a new one is typed, and opens the giving page', async () => {
    window.history.replaceState({}, '', '/app/payment-settings')
    sessionStorage.clear()
    const sent = server({ ...base, 'GET /api/payment-settings': [200, settings], 'PUT /api/payment-settings': [200, { ok: true }] })
    render(<App />)
    const key = await screen.findByLabelText(/^Secret key/)
    expect((key as HTMLInputElement).value).toBe('')
    expect(screen.getByText('Saved. Leave empty to keep it.')).toBeTruthy()
    fireEvent.click(screen.getByLabelText('Open the giving page'))
    fireEvent.click(screen.getByRole('button', { name: 'Save' }))
    await waitFor(() => expect(sent.find((s) => s.method === 'PUT')?.body).toEqual({ provider: 'paystack', keys: {}, giving_open: true, events_open: false }))
    expect(screen.getByText('https://church.example.test/give')).toBeTruthy()
  })

  it('lists online payments and asks the provider again about one still waiting', async () => {
    window.history.replaceState({}, '', '/app/online-payments')
    sessionStorage.clear()
    const row = { id: 'p1', at: '2026-12-10T10:00:00Z', purpose: 'gift', what: 'Tithe', unit: 'Lamashegu Assembly', name: 'Kofi Online', amount_minor: 12550, currency: 'GHS',
      provider: 'Paystack', reference: 'ZOE-ABC', provider_ref: null, channel: null, status: 'pending', status_label: 'Waiting for the provider', status_note: null, receipt_no: null }
    const sent = server({ ...base, 'GET /api/online-payments': [200, { rows: [row], total: 1 }], 'POST /api/online-payments/p1/check': [200, { status: 'paid' }] })
    render(<App />)
    expect(await screen.findByText('Kofi Online')).toBeTruthy()
    expect(screen.getByText(/GHS\s?125\.50/)).toBeTruthy()
    fireEvent.click(screen.getByRole('button', { name: 'Ask again' }))
    await waitFor(() => expect(sent.some((s) => s.method === 'POST' && s.path === '/api/online-payments/p1/check')).toBe(true))
  })
})
