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

const menu = {
  tabs: [
    { label: 'Structure', icon: 'structure', sections: [{ label: 'Structure', groups: [{ label: '', items: [{ label: 'Places', url: '/structure', words: [] }] }] }] },
    { label: 'People', icon: 'staff', sections: [{ label: 'People', groups: [{ label: 'Staff', items: [{ label: 'Staff', url: '/staff', words: [] }, { label: 'Roles', url: '/roles', words: [] }] }] }] },
  ],
  create: [],
}
const shell = (look = 'side') => ({
  church: { name: 'Grace Chapel International', short_name: 'GCI', has_logo: false }, menu,
  prefs: { look, appearance: 'light', favourites: [], portal: null }, todo: { count: 2, url: '/todo' }, can_let_support_connect: false, idle_minutes: 0,
})
const portal = { reminders: [{ label: 'Staff still to choose their own password', count: 2, url: '/staff', urgent: false }], figures: [{ label: 'Districts', value: 3, url: '/structure' }] }

afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState({}, '', '/') })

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
      'GET /api/shell': [200, shell()],
      'GET /api/portal': [200, portal],
    })
    render(<App />)
    expect(await screen.findByText('Grace Chapel International')).toBeTruthy()
    fireEvent.change(screen.getByLabelText(/E-mail address/), { target: { value: 'ama@example.test' } })
    fireEvent.change(screen.getByLabelText(/^Password/), { target: { value: 'Ama-password-12' } })
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }))
    fireEvent.change(await screen.findByRole('textbox', { name: /^Code/ }), { target: { value: '123456' } })
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }))

    // The Church Portal: greeting, what waits, the church at a glance.
    expect(await screen.findByText(/^Good (morning|afternoon|evening), Ama$/)).toBeTruthy()
    expect(await screen.findByText('Staff still to choose their own password')).toBeTruthy()
    expect(screen.getByRole('heading', { name: 'Church Portal' })).toBeTruthy()
    expect(sent.find((r) => r.path === '/auth/two-step')?.body).toEqual({ method: 'app', code: '123456' })
  })

  it('shows the church first, powered by Ecclesia, the menu the server gives, and the licence warning; each person keeps their own look', async () => {
    const sent = server({
      'GET /api/public': [200, info],
      'GET /auth/me': [200, me],
      'GET /api/account/access': [200, { permissions: ['structure.view', 'staff.view'], church_wide: [], rank: 0 }],
      'GET /api/licence': [200, { state: 'grace', read_only: false, message: 'The licence ended; 10 days of grace left.', days_left: -4 }],
      'GET /api/notifications': [200, { unread: 0, items: [] }],
      'GET /api/shell': [200, shell('side')],
      'GET /api/portal': [200, portal],
      'PUT /api/prefs': [200, shell('top').prefs],
    })
    render(<App />)
    const rail = await screen.findByRole('navigation', { name: 'Menu' })
    expect(rail.closest('[data-look]')?.getAttribute('data-look')).toBe('side')
    expect(rail.closest('[data-product]')?.getAttribute('data-product')).toBe('ecclesia')
    expect(rail.textContent).toContain('Structure')
    expect(rail.textContent).toContain('People')
    expect(rail.textContent).not.toContain('Church')
    expect(screen.getByText('GCI')).toBeTruthy()
    expect(screen.getByText(/10 days of grace left/)).toBeTruthy()

    // Ctrl+K finds a page of the menu.
    fireEvent.keyDown(window, { key: 'k', ctrlKey: true })
    fireEvent.change(await screen.findByRole('combobox'), { target: { value: 'roles' } })
    expect(await screen.findByRole('option', { name: /Roles/ })).toBeTruthy()

    // The menu across the top, kept for the person on the server.
    fireEvent.change(screen.getByRole('combobox'), { target: { value: 'menu' } })
    fireEvent.click(await screen.findByRole('option', { name: /Put the menu across the top/ }))
    await waitFor(() => expect(sent.find((r) => r.path === '/api/prefs')?.body).toEqual({ look: 'top' }))
    await waitFor(() => expect(document.querySelector('[data-look]')?.getAttribute('data-look')).toBe('top'))
  })

  it('makes someone whose password was set for them choose their own first', async () => {
    server({ 'GET /api/public': [200, info], 'GET /auth/me': [200, { ...me, must_change_password: true }] })
    render(<App />)
    await waitFor(() => expect(screen.getByText(/Choose your own password/)).toBeTruthy())
  })
})
