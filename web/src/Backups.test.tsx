import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from './App'

// Part 12b: the backups list, Back up now, and what the page says when the server is not ready.

type Reply = [number, unknown]

function server(routes: Record<string, Reply>) {
  const sent: { method: string; path: string }[] = []
  vi.stubGlobal('fetch', vi.fn(async (path: string, init: RequestInit) => {
    const method = init?.method ?? 'GET'
    sent.push({ method, path })
    const [status, body] = routes[`${method} ${path}`] ?? [404, { message: 'Not found' }]
    return new Response(JSON.stringify(body), { status })
  }))
  return sent
}

const me = { id: '1', name: 'IT Person', email: 'it@example.test', must_set_up_two_step: false, must_change_password: false, two_step: [], passkeys: 0, roles: [] }
const shell = { church: { name: 'Grace Chapel International', short_name: 'GCI', has_logo: false }, menu: { tabs: [], create: [] },
  prefs: { look: 'side', appearance: 'light', favourites: [], portal: null }, todo: { count: 0, url: '/todo' }, can_let_support_connect: false, idle_minutes: 0 }
const base = (backups: unknown): Record<string, Reply> => ({
  'GET /api/public': [200, { installed: true, name: 'Grace Chapel International', short_name: 'GCI', has_logo: false, product: 'ZionEX Zoe' }],
  'GET /auth/me': [200, me],
  'GET /api/account/access': [200, { permissions: ['backups.manage'], church_wide: ['backups.manage'], rank: 0 }],
  'GET /api/licence': [200, { state: 'active', read_only: false, message: null, days_left: 300 }],
  'GET /api/notifications': [200, { unread: 0, items: [] }],
  'GET /api/shell': [200, shell],
  'GET /api/backups': [200, backups],
  'POST /api/backups': [202, { started: true }],
})
const setup = { passphrase_set: true, tools: 'pg_dump (PostgreSQL) 17.6', folder: '/var/www/zoe/server/storage/app/backups', time: '02:00', keep: 7 }

afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState({}, '', '/') })

describe('backups', () => {
  it('lists backups with their checks and starts one', async () => {
    window.history.replaceState({}, '', '/app/backups')
    const sent = server(base({ setup, runs: [{ id: 'r1', file_name: 'zionex-zoe-hq-20261212-020000.synbak', status: 'ok', started_by: 'Nightly backup',
      started_at: '2026-12-12T02:00:00Z', finished_at: '2026-12-12T02:01:00Z', size_bytes: 52428800, error: null, verified_at: '2026-12-13T04:30:00Z',
      verify_result: 'Restore drill passed: every counted table matches', verify_ok: true, on_server: true }] }))
    render(<App />)
    expect(await screen.findByText('Nightly backup')).toBeTruthy()
    expect(screen.getByText('50.0 MB')).toBeTruthy()
    expect(screen.getByText('Passed')).toBeTruthy()
    expect(screen.getByRole('link', { name: 'Download' }).getAttribute('href')).toBe('/api/backups/r1/download')
    fireEvent.click(screen.getByRole('button', { name: 'Back up now' }))
    await waitFor(() => expect(sent.some((s) => s.method === 'POST' && s.path === '/api/backups')).toBe(true))
    expect(await screen.findByText(/The backup is being made/)).toBeTruthy()
  })

  it('says how to set the passphrase before any backup can be made', async () => {
    window.history.replaceState({}, '', '/app/backups')
    server(base({ setup: { ...setup, passphrase_set: false }, runs: [] }))
    render(<App />)
    expect(await screen.findByText('No backup passphrase yet')).toBeTruthy()
    expect((screen.getByRole('button', { name: 'Back up now' }) as HTMLButtonElement).disabled).toBe(true)
  })
})
