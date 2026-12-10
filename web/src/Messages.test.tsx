import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from './App'

// Part 6a screens: writing an SMS (who gets it, the words, sending) and the settings keeping keys out of sight.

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
const base = {
  'GET /api/public': [200, { installed: true, name: 'Grace Chapel International', short_name: 'GCI', has_logo: false, product: 'ZionEX Zoe' }],
  'GET /auth/me': [200, me],
  'GET /api/account/access': [200, { permissions: ['messages.send'], church_wide: [], rank: 0 }],
  'GET /api/licence': [200, { state: 'active', read_only: false, message: null, days_left: 300 }],
  'GET /api/notifications': [200, { unread: 0, items: [] }],
  'GET /api/shell': [200, shell],
} satisfies Record<string, Reply>
const MID = '0193b6e0-0000-7000-8000-0000000000aa'
const options = {
  places: [{ id: 'a1', name: 'Lamashegu Assembly', level: 'assembly' }], groups: [{ id: 'g1', name: 'Choir', unit: 'Lamashegu Assembly' }], departments: [],
  stages: [{ id: 's1', name: 'Member' }], templates: [{ id: 't1', name: 'Welcome', channel: 'sms', subject: null, body: 'Welcome {first_name}!' }],
  placeholders: { '{first_name}': 'First name', '{name}': 'Full name' }, sms: { ready: true, provider: 'Arkesel', sender: 'Grace', max: 640 },
  email: { ready: false, max: 20000 }, skipped: { no_address: 'No number or e-mail', refused: 'Said no to messages' }, can_set_up: false,
}

afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState({}, '', '/') })

describe('messages', () => {
  it('writes an SMS from a saved wording, says who gets it, and sends it', async () => {
    window.history.replaceState({}, '', '/app/messages/new?channel=sms')
    sessionStorage.clear()
    const sent = server({
      ...base,
      'GET /api/messages/options': [200, options],
      'POST /api/messages/preview': [200, { total: 5, will_get: 3, skipped: { no_address: 1, refused: 1 }, parts: 3, sample: ['Ama Mensah', 'Kofi Mensah', 'Esi Mensah'],
        measure: { parts: 1, plain: true, length: 21 } }],
      'POST /api/messages': [201, { id: MID }],
      [`GET /api/messages/${MID}`]: [200, { id: MID, channel: 'sms', subject: null, preview: 'Welcome', audience: 'Everyone at Lamashegu Assembly', status: 'sent',
        send_at: '2026-12-13T09:00:00Z', by: 'Pastor Esi', unit_id: 'a1', body: 'Welcome {first_name}!', error: null, cancel_reason: null, finished_at: null,
        figures: { queued: 0, sent: 1, delivered: 2, failed: 0, skipped: 2, parts: 3 }, skipped: {}, skip_labels: {}, can: { cancel: false, retry: false } }],
      [`GET /api/messages/${MID}/recipients`]: [200, { rows: [], total: 0 }],
    })
    render(<App />)
    expect(await screen.findByRole('heading', { name: 'New SMS' })).toBeTruthy()
    fireEvent.change(screen.getByLabelText('Start from a saved wording'), { target: { value: 't1' } })
    expect((screen.getByLabelText(/^Message/) as HTMLTextAreaElement).value).toBe('Welcome {first_name}!')
    expect(await screen.findByText('3 people get it')).toBeTruthy()
    expect(screen.getByText('1 not: Said no to messages')).toBeTruthy()
    fireEvent.click(screen.getByRole('button', { name: 'Send it' }))
    await vi.waitFor(() => expect(sent.some((r) => r.method === 'POST' && r.path === '/api/messages')).toBe(true))
    const body = sent.find((r) => r.method === 'POST' && r.path === '/api/messages')!.body as Record<string, unknown>
    expect(body).toMatchObject({ unit_id: 'a1', channel: 'sms', body: 'Welcome {first_name}!', send_at: null })
    expect(await screen.findByText('SMS used')).toBeTruthy()
  })

  it('never shows the provider keys back, and keeps them when left empty', async () => {
    window.history.replaceState({}, '', '/app/message-settings')
    sessionStorage.clear()
    const settings = { sms_provider: 'arkesel', sms_sender: 'Grace', country_code: '233', audience_rule: 'not_refused', ready: true,
      providers: { hubtel: 'Hubtel', arkesel: 'Arkesel', mnotify: 'mNotify (BMS)', twilio: 'Twilio' },
      keys: { arkesel: { api_key: { label: 'API key', saved: '…1234' } }, hubtel: {}, mnotify: {}, twilio: {} },
      audience_rules: { not_refused: 'Everyone who has not said no', agreed: 'Only those who agreed to messages' }, email_ready: false, mail_from: null }
    const sent = server({ ...base, 'GET /api/message-settings': [200, settings], 'PUT /api/message-settings': [200, settings] })
    render(<App />)
    expect(await screen.findByText('Saved (…1234). Leave empty to keep it.')).toBeTruthy()
    expect((screen.getByLabelText('API key') as HTMLInputElement).value).toBe('')
    fireEvent.click(screen.getByRole('button', { name: 'Save' }))
    await vi.waitFor(() => expect(sent.some((r) => r.method === 'PUT')).toBe(true))
    expect(sent.find((r) => r.method === 'PUT')!.body).toMatchObject({ sms_provider: 'arkesel', keys: {} })
    expect(await screen.findByText('Saved.')).toBeTruthy()
  })
})
