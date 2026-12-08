import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from './App'

type Reply = [number, unknown]

/** Answers fetch by method and path; records what was sent. */
function server(routes: Record<string, Reply | (() => Reply)>) {
  const sent: { method: string; path: string; body: unknown }[] = []
  vi.stubGlobal('fetch', vi.fn(async (path: string, init: RequestInit) => {
    const method = init?.method ?? 'GET'
    sent.push({ method, path, body: init?.body ? JSON.parse(String(init.body)) : null })
    const r = routes[`${method} ${path}`]
    const [status, body] = typeof r === 'function' ? r() : r ?? [404, { message: 'Not found' }]
    return new Response(JSON.stringify(body), { status })
  }))
  return sent
}

const info = { installed: true, name: 'Grace Chapel International', short_name: 'GCI', has_logo: false, product: 'ZionEX Ecclesia' }
const me = { id: '1', name: 'Ama Mensah', email: 'ama@example.test', must_set_up_two_step: false, must_change_password: false, two_step: ['app'],
  passkeys: 0, roles: [{ role: 'secretary', name: 'Secretary', at: 'Tamale District', department: null, group: null }] }

afterEach(() => { cleanup(); vi.unstubAllGlobals() })

describe('the back office', () => {
  it('signs in with a password, then asks for the second step', async () => {
    let signedIn = false
    const sent = server({
      'GET /api/public': [200, info],
      'GET /auth/me': () => (signedIn ? [200, me] : [401, { message: 'Unauthenticated.' }]),
      'POST /auth/sign-in': [200, { step: 'two_step', method: 'app', methods: ['app'] }],
      'POST /auth/two-step': () => { signedIn = true; return [200, { step: 'signed_in' }] },
      'GET /api/account/access': [200, { permissions: ['structure.view'], church_wide: [], rank: 0 }],
      'GET /api/licence': [200, { state: 'active', read_only: false, message: null, days_left: 300 }],
      'GET /api/notifications': [200, { unread: 0, items: [] }],
    })
    render(<App />)
    expect(await screen.findByText('Grace Chapel International')).toBeTruthy()
    fireEvent.change(screen.getByLabelText(/E-mail address/), { target: { value: 'ama@example.test' } })
    fireEvent.change(screen.getByLabelText(/^Password/), { target: { value: 'Ama-password-12' } })
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }))
    fireEvent.change(await screen.findByRole('textbox', { name: /^Code/ }), { target: { value: '123456' } })
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }))

    expect(await screen.findByText('Welcome, Ama')).toBeTruthy()
    expect(sent.find((r) => r.path === '/auth/two-step')?.body).toEqual({ method: 'app', code: '123456' })
  })

  it('shows only the menu entries the person may open, and the licence warning', async () => {
    server({
      'GET /api/public': [200, info],
      'GET /auth/me': [200, me],
      'GET /api/account/access': [200, { permissions: ['structure.view', 'staff.view'], church_wide: [], rank: 0 }],
      'GET /api/licence': [200, { state: 'grace', read_only: false, message: 'The licence ended; 10 days of grace left.', days_left: -4 }],
      'GET /api/notifications': [200, { unread: 0, items: [] }],
    })
    render(<App />)
    const menu = await screen.findByRole('navigation', { name: 'Main menu' })
    const entries = Array.from(menu.querySelectorAll('button')).map((b) => b.textContent)
    expect(entries).toEqual(['Home', 'Structure', 'Staff', 'Roles', 'My account'])
    expect(screen.getByText(/10 days of grace left/)).toBeTruthy()
  })

  it('makes someone whose password was set for them choose their own first', async () => {
    server({ 'GET /api/public': [200, info], 'GET /auth/me': [200, { ...me, must_change_password: true }] })
    render(<App />)
    await waitFor(() => expect(screen.getByText(/Choose your own password/)).toBeTruthy())
  })
})
