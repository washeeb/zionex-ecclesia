import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { MyApp } from './my/MyApp'

// Part 11a: the member app at /my/ (sign-in, details, family, changes). The office's side is in MemberChanges.test.tsx
// (the two apps are separate pages, each with its own address base).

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

const info = { name: 'Grace Chapel International', short_name: 'GCI', has_logo: false, sms: true }
const kofi = { id: 'm1', first_name: 'Kofi', last_name: 'Mensah', number: 'GCI-M00001', has_password: false, passkeys: 0 }
const details = (first: string) => ({ first_name: first, last_name: 'Mensah', other_names: null, gender: 'male', date_of_birth: '1980-03-04', phone: '0243334444',
  email: null, address: null, occupation: null, marital_status: 'married', allergies: null })

afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState({}, '', '/') })

describe('member app', () => {
  it('says so when the church has not turned it on', async () => {
    window.history.replaceState({}, '', '/my/')
    server({ 'GET /my-api/info': [404, { message: 'Not found' }] })
    render(<MyApp />)
    expect(await screen.findByText(/not turned on for this church/)).toBeTruthy()
  })

  it('signs a member in with a code, choosing who among a family sharing a phone', async () => {
    window.history.replaceState({}, '', '/my/')
    let signedIn = false
    const sent = server({
      'GET /my-api/info': [200, info],
      'GET /my-api/auth/me': () => (signedIn ? [200, kofi] : [401, { message: 'Unauthenticated.' }]),
      'POST /my-api/auth/send': [200, { by: 'sms', message: 'If that number is on a church record, a code is on its way to it.' }],
      'POST /my-api/auth/code': [200, { step: 'choose', people: [{ id: 'm1', name: 'Kofi M.' }, { id: 'm2', name: 'Efua M.' }] }],
      'POST /my-api/auth/choose': () => { signedIn = true; return [200, { step: 'signed_in' }] },
    })
    render(<MyApp />)
    fireEvent.change(await screen.findByLabelText(/Your phone number or e-mail address/), { target: { value: '024 333 4444' } })
    fireEvent.click(screen.getByRole('button', { name: 'Send me a code' }))
    expect(await screen.findByText(/a code is on its way/)).toBeTruthy()
    fireEvent.change(screen.getByLabelText(/^Code/), { target: { value: '123456' } })
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }))
    fireEvent.click(await screen.findByRole('button', { name: 'Kofi M.' }))
    expect(await screen.findByText('Hello, Kofi')).toBeTruthy()
    expect(sent.find((s) => s.path === '/my-api/auth/choose')?.body).toEqual({ member_id: 'm1' })
    // The menu at the bottom: Home, My details, Settings.
    expect(screen.getByRole('navigation', { name: 'Member app' })).toBeTruthy()
  })

  it('offers an e-mail link when the church has no SMS', async () => {
    window.history.replaceState({}, '', '/my/')
    server({ 'GET /my-api/info': [200, { ...info, sms: false }], 'GET /my-api/auth/me': [401, {}],
      'POST /my-api/auth/send': [200, { by: 'email', message: 'If that address is on a church record, a sign-in link is on its way to it.' }] })
    render(<MyApp />)
    fireEvent.change(await screen.findByLabelText(/Your e-mail address/), { target: { value: 'kofi@example.test' } })
    fireEvent.click(screen.getByRole('button', { name: 'Send me a sign-in link' }))
    expect(await screen.findByText(/a sign-in link is on its way/)).toBeTruthy()
  })

  it('signs in from an e-mailed link, once', async () => {
    window.history.replaceState({}, '', '/my/sign-in/link?token=abc')
    let signedIn = false
    const sent = server({
      'GET /my-api/info': [200, info],
      'GET /my-api/auth/me': () => (signedIn ? [200, kofi] : [401, {}]),
      'POST /my-api/auth/link': () => { signedIn = true; return [200, { step: 'signed_in' }] },
    })
    render(<MyApp />)
    expect(await screen.findByText('Hello, Kofi')).toBeTruthy()
    expect(sent.filter((s) => s.path === '/my-api/auth/link')).toHaveLength(1)
  })

  it('shows the member\'s details and children, and sends only what changed to the office', async () => {
    window.history.replaceState({}, '', '/my/profile')
    const sent = server({
      'GET /my-api/info': [200, info],
      'GET /my-api/auth/me': [200, kofi],
      'GET /my-api/profile': [200, {
        me: { id: 'm1', number: 'GCI-M00001', details: details('Kofi'), pending: null, assembly: 'Lamashegu Assembly' },
        household: { name: 'Mensah household', role: 'head', people: [{ id: 'm2', first_name: 'Efua', role: 'spouse' }, { id: 'm3', first_name: 'Kojo', role: 'child' }] },
        children: [{ id: 'm3', number: 'GCI-M00003', details: details('Kojo'), pending: { id: 'c9', changes: { allergies: 'Peanuts' }, at: '2026-12-11' } }],
        last_decision: { status: 'declined', reason: 'Bring your marriage certificate.', at: '2026-12-10' },
      }],
      'POST /my-api/profile/changes': [201, { id: 'c1', status: 'pending', message: 'Sent to the church office.' }],
    })
    render(<MyApp />)
    expect(await screen.findByText(/Bring your marriage certificate/)).toBeTruthy()
    expect(screen.getByText('Mensah household')).toBeTruthy()
    expect(screen.getByText(/Waiting for the office: Allergies to Peanuts/)).toBeTruthy()
    fireEvent.click(screen.getAllByRole('button', { name: 'Ask for a change' })[0])
    const dialog = await screen.findByRole('dialog')
    // Focus goes into the dialog as it does for a person (the dialog keeps the rest of the page out of reach meanwhile).
    const phone = within(dialog).getByLabelText('Phone')
    phone.focus()
    fireEvent.change(phone, { target: { value: '0207776666' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Send to the office' }))
    await waitFor(() => expect(sent.find((s) => s.method === 'POST')?.body).toEqual({ member_id: 'm1', details: { phone: '0207776666' } }))
    expect(await screen.findByText('Sent to the church office.')).toBeTruthy()
  })
})
