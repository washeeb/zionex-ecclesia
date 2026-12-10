import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from './App'

// Part 7b screens: an expense (minor units, told when it waits for approval) and the budget sheet.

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
  'GET /api/account/access': [200, { permissions: ['finance.view', 'finance.manage'], church_wide: [], rank: 0 }],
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

describe('church accounts', () => {
  it('records an expense in minor units and says when it waits for approval', async () => {
    window.history.replaceState({}, '', '/app/cash-book')
    sessionStorage.clear()
    const sent = server({ ...base,
      'GET /api/finance/entries': [200, { rows: [], total: 0, sum_minor: 0 }],
      'POST /api/finance/entries': [201, { id: 'e1', status: 'waiting' }],
    })
    render(<App />)
    fireEvent.click(await screen.findByRole('button', { name: 'Income or expense' }))
    expect(await screen.findByText(/Over GHS\s?200\.00 waits for approval/)).toBeTruthy()
    // Focus each field first, as a person does: a change with the focus outside the dialog lets Fluent hide the dialog.
    const fill = (field: HTMLElement, value: string) => { field.focus(); fireEvent.change(field, { target: { value } }) }
    fill(screen.getByLabelText(/^Spent on/), 'c1')
    fill(screen.getByLabelText(/^Amount/), '350')
    fill(screen.getByLabelText('Paid to'), 'Shell Tamale')
    fireEvent.click(await screen.findByRole('button', { name: 'Save' }))
    expect(await screen.findByText(/waits for someone who approves payments/)).toBeTruthy()
    expect(sent.find((s) => s.method === 'POST')?.body).toMatchObject({ kind: 'expense', money_account_id: 'm1', category_id: 'c1', amount_minor: 35000, party: 'Shell Tamale' })
  })

  it('saves a budget line in minor units and shows what is left', async () => {
    window.history.replaceState({}, '', '/app/budgets')
    sessionStorage.clear()
    const year = new Date().getFullYear()
    const sent = server({ ...base,
      [`GET /api/finance/budget?unit_id=a1&year=${year}`]: [200, { can_manage: true, rows: [{ id: 'c1', name: 'Transport', kind: 'expense', budget_minor: 100000, actual_minor: 30000 }] }],
      'PUT /api/finance/budget': [200, { changed: 1 }],
    })
    render(<App />)
    expect(await screen.findByText(/GHS\s?700\.00/)).toBeTruthy()
    fireEvent.click(screen.getByRole('button', { name: 'Change the budget' }))
    fireEvent.change(await screen.findByLabelText('Budget for Transport'), { target: { value: '1,500' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save the budget' }))
    await waitFor(() => expect(sent.find((s) => s.method === 'PUT')?.body).toEqual({ unit_id: 'a1', year, amounts: { c1: 150000 } }))
  })
})
