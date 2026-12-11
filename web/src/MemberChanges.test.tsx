import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from './App'

// Part 11a: changes members asked for in the member app, approved or declined by the office.

type Reply = [number, unknown] | (() => [number, unknown])

function server(routes: Record<string, Reply>) {
  const sent: { method: string; path: string; body: unknown }[] = []
  vi.stubGlobal('fetch', vi.fn(async (path: string, init: RequestInit) => {
    const method = init?.method ?? 'GET'
    sent.push({ method, path, body: init?.body && typeof init.body === 'string' ? JSON.parse(init.body) : null })
    const r = routes[`${method} ${path}`] ?? routes[`${method} ${path.split('?')[0]}`] ?? [404, { message: 'Not found' }]
    const [status, body] = typeof r === 'function' ? r() : r
    return new Response(JSON.stringify(body), { status })
  }))
  return sent
}

afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState({}, '', '/') })

const staff = { id: '1', name: 'Pastor Esi', email: 'pastor@example.test', must_set_up_two_step: false, must_change_password: false, two_step: [], passkeys: 0, roles: [] }
const shell = { church: { name: 'Grace Chapel International', short_name: 'GCI', has_logo: false }, menu: { tabs: [], create: [] },
  prefs: { look: 'side', appearance: 'light', favourites: [], portal: null }, todo: { count: 0, url: '/todo' }, can_let_support_connect: false, idle_minutes: 0 }

describe('changes from the app (office)', () => {
  it('lists what members asked for and approves or declines with a reason', async () => {
    window.history.replaceState({}, '', '/app/member-changes')
    sessionStorage.clear()
    const sent = server({
      'GET /api/public': [200, { installed: true, name: 'Grace Chapel International', short_name: 'GCI', has_logo: false, product: 'ZionEX Zoe' }],
      'GET /auth/me': [200, staff],
      'GET /api/account/access': [200, { permissions: ['members.manage'], church_wide: [], rank: 0 }],
      'GET /api/licence': [200, { state: 'active', read_only: false, message: null, days_left: 300 }],
      'GET /api/notifications': [200, { unread: 0, items: [] }],
      'GET /api/shell': [200, shell],
      'GET /api/member-changes': [200, [{ id: 'c1', asked_at: '2026-12-11T10:00:00Z', member: { id: 'm1', name: 'Kofi Mensah', reference: 'GCI-M00001', unit: 'Lamashegu Assembly' },
        changes: [{ field: 'phone', from: '0243334444', to: '0207776666' }, { field: 'gender', from: null, to: 'male' }] }]],
      'POST /api/member-changes/c1/approve': [200, { id: 'c1', status: 'approved' }],
      'POST /api/member-changes/c1/decline': [200, { id: 'c1', status: 'declined' }],
    })
    render(<App />)
    expect(await screen.findByText('0207776666')).toBeTruthy()
    expect(screen.getByText('Male')).toBeTruthy()
    fireEvent.click(screen.getByRole('button', { name: 'Decline' }))
    const why = await screen.findByLabelText(/Why \(the member sees this\)/)
    why.focus()
    fireEvent.change(why, { target: { value: 'Come to the office with your ID.' } })
    const dialog = await screen.findByRole('dialog')
    fireEvent.click(Array.from(dialog.querySelectorAll('button')).find((b) => b.textContent === 'Decline')!)
    await waitFor(() => expect(sent.find((s) => s.path.endsWith('/decline'))?.body).toEqual({ reason: 'Come to the office with your ID.' }))
    // The page behind a closing dialog stays out of reach until it has gone, as for a person.
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull())
    fireEvent.click(await screen.findByRole('button', { name: 'Approve' }))
    await waitFor(() => expect(sent.some((s) => s.path.endsWith('/approve'))).toBe(true))
  })
})
