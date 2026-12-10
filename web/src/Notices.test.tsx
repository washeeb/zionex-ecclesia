import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from './App'

// Part 6b: notices showing now, and putting one up.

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

const me = { id: '1', name: 'Pastor Esi', email: 'pastor@example.test', must_set_up_two_step: false, must_change_password: false, two_step: [], passkeys: 0, roles: [] }
const shell = { church: { name: 'Grace Chapel International', short_name: 'GCI', has_logo: false }, menu: { tabs: [], create: [] },
  prefs: { look: 'side', appearance: 'light', favourites: [], portal: null }, todo: { count: 0, url: '/todo' }, can_let_support_connect: false, idle_minutes: 0 }

afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState({}, '', '/') })

describe('notices', () => {
  it('lists the notices showing now and puts a new one up', async () => {
    window.history.replaceState({}, '', '/app/announcements')
    sessionStorage.clear()
    const sent = server({
      'GET /api/public': [200, { installed: true, name: 'Grace Chapel International', short_name: 'GCI', has_logo: false, product: 'ZionEX Zoe' }],
      'GET /auth/me': [200, me],
      'GET /api/account/access': [200, { permissions: ['announcements.manage'], church_wide: [], rank: 0 }],
      'GET /api/licence': [200, { state: 'active', read_only: false, message: null, days_left: 300 }],
      'GET /api/notifications': [200, { unread: 0, items: [] }],
      'GET /api/shell': [200, shell],
      'GET /api/announcements': [200, { rows: [{ id: 'n1', title: 'District convention', body: 'All assemblies meet at Tamale.', starts_on: '2026-12-10',
        ends_on: '2026-12-17', pinned: true, status: 'published', unit: { id: 'd1', name: 'Tamale District' }, by: 'Pastor Esi', can_manage: false }],
        total: 1, page: 1, per_page: 50, can_write: true }],
      'GET /api/announcements/options': [200, { places: [{ id: 'a1', name: 'Lamashegu Assembly' }] }],
      'POST /api/announcements': [201, { id: 'n2' }],
    })
    render(<App />)
    expect(await screen.findByText('District convention')).toBeTruthy()
    expect(screen.getByText('Pinned')).toBeTruthy()
    fireEvent.click(screen.getByRole('button', { name: 'Put up a notice' }))
    // Focus goes into the dialog as it does for a person; the dialog keeps the rest of the page out of reach meanwhile.
    const title = await screen.findByLabelText(/^Title/)
    title.focus()
    fireEvent.change(title, { target: { value: 'Harvest' } })
    fireEvent.change(screen.getByLabelText(/^What it says/), { target: { value: 'Bring your harvest on Sunday.' } })
    await waitFor(() => expect(sent.some((s) => s.path === '/api/announcements/options')).toBe(true))
    fireEvent.click(await screen.findByRole('button', { name: 'Put it up' }))
    await waitFor(() => expect(sent.find((s) => s.method === 'POST')?.body).toMatchObject({ unit_id: 'a1', title: 'Harvest', publish: true, ends_on: null }))
  })
})
