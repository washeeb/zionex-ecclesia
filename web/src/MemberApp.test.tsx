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

  it('takes a gift to the provider\'s page and shows the member\'s own giving', async () => {
    window.history.replaceState({}, '', '/my/give')
    const sent = server({
      'GET /my-api/info': [200, info],
      'GET /my-api/auth/me': [200, kofi],
      'GET /my-api/giving': [200, { open: true, currency: 'GHS', provider: 'Paystack', needs_email: false, funds: [{ id: 'f1', name: 'Tithe' }, { id: 'f2', name: 'Offering' }],
        projects: [], gifts: [{ id: 'g1', given_on: '2026-12-06', fund: 'Tithe', amount_minor: 2000, currency: 'GHS', receipt_no: 'GCI-GR000001', method: 'cash' }],
        this_year_minor: 2000 }],
      'POST /my-api/give': [201, { checkout_url: 'https://checkout.paystack.com/abc', reference: 'GCI-ABC' }],
    })
    render(<MyApp />)
    expect(await screen.findByText('Receipt GCI-GR000001')).toBeTruthy()
    expect(screen.getAllByText('GHS 20.00').length).toBeGreaterThan(0)
    fireEvent.change(screen.getByLabelText(/^Amount/), { target: { value: '1,250.5' } })
    fireEvent.click(screen.getByRole('button', { name: 'Continue to pay' }))
    await waitFor(() => expect(sent.find((s) => s.method === 'POST')?.body).toEqual({ fund_id: 'f1', amount_minor: 125050, project_id: null, email: null }))
  })

  it('says how a payment went when the member comes back from the provider', async () => {
    window.history.replaceState({}, '', '/my/payment?ref=GCI-ABC')
    server({
      'GET /my-api/info': [200, info],
      'GET /my-api/auth/me': [200, kofi],
      'GET /my-api/payments/GCI-ABC': [200, { status: 'paid', purpose: 'gift', amount_minor: 5000, currency: 'GHS', what: 'Tithe', receipt_no: 'GCI-GR000002', reference: 'GCI-ABC' }],
    })
    render(<MyApp />)
    expect(await screen.findByText(/Your Tithe of GHS 50.00 has been received/)).toBeTruthy()
    expect(screen.getByText(/Receipt number GCI-GR000002/)).toBeTruthy()
  })

  it('registers for an event and shows the door code and what is still to pay', async () => {
    window.history.replaceState({}, '', '/my/events')
    let registered = false
    const camp = { id: 'e1', title: 'Youth camp', description: null, venue: 'Church hall', starts_at: '2026-12-20T09:00:00Z', ends_at: null, place: 'Lamashegu Assembly',
      registration: true, seats_left: 8, waitlist: false, tickets: [{ id: 't1', name: 'Free', price_minor: 0, currency: 'GHS', left: null },
        { id: 't2', name: 'With meals', price_minor: 5000, currency: 'GHS', left: null }] }
    const sent = server({
      'GET /my-api/info': [200, info],
      'GET /my-api/auth/me': [200, kofi],
      'GET /my-api/events': () => [200, { pay_online: true, events: [{ ...camp, mine: registered ? { id: 'r1', status: 'confirmed', code: 'K7Q2', seats: 2, ticket: 'With meals',
        amount_minor: 10000, currency: 'GHS', paid: false, needs_payment: true, receipt_no: null, reference: 'GCI-E0001' } : null }] }],
      'POST /my-api/events/e1/register': () => { registered = true; return [201, { id: 'r1' }] },
    })
    render(<MyApp />)
    fireEvent.change(await screen.findByLabelText('Ticket'), { target: { value: 't2' } })
    fireEvent.change(screen.getByLabelText('Seats'), { target: { value: '2' } })
    fireEvent.click(screen.getByRole('button', { name: 'Register, GHS 100.00' }))
    expect(await screen.findByText('K7Q2')).toBeTruthy()
    expect(sent.find((s) => s.method === 'POST')?.body).toEqual({ ticket_id: 't2', seats: 2 })
    expect(screen.getByRole('button', { name: 'Pay GHS 100.00 now' })).toBeTruthy()
  })

  it('sends a prayer request and lists what the member asked, with the menu showing More', async () => {
    window.history.replaceState({}, '', '/my/prayer')
    let sent = false
    const mine = { id: 'p1', request: 'Healing for my mother', sharing: 'church', anonymous: true, status: 'open', testimony: null, sent_on: '2026-12-11', answered_on: null }
    const calls = server({
      'GET /my-api/info': [200, info],
      'GET /my-api/auth/me': [200, kofi],
      'GET /my-api/prayers': () => [200, { requests: sent ? [mine] : [] }],
      'POST /my-api/prayers': () => { sent = true; return [201, mine] },
    })
    render(<MyApp />)
    fireEvent.change(await screen.findByLabelText(/Your request/), { target: { value: 'Healing for my mother' } })
    fireEvent.click(screen.getByLabelText(/The church \(it may be read out/))
    fireEvent.click(await screen.findByLabelText(/Leave my name out/))
    fireEvent.click(screen.getByRole('button', { name: 'Send' }))
    expect(await screen.findByText('The church, without your name', { exact: false })).toBeTruthy()
    expect(calls.find((c) => c.method === 'POST')?.body).toEqual({ request: 'Healing for my mother', sharing: 'church', anonymous: true })
    expect(screen.getByRole('button', { name: 'More' }).getAttribute('aria-current')).toBe('page')
  })

  it('shows the member\'s groups with who leads them', async () => {
    window.history.replaceState({}, '', '/my/groups')
    server({
      'GET /my-api/info': [200, info],
      'GET /my-api/auth/me': [200, kofi],
      'GET /my-api/groups': [200, { groups: [{ id: 'g1', name: 'Lamashegu home cell', kind: 'cell', place: 'Lamashegu Assembly', role: 'member', since: '2026-01-04',
        leaders: [{ name: 'Ama Mensah', role: 'leader' }], last_met: '2026-12-09' }], departments: [{ id: 'd1', name: 'Ushering', place: 'Lamashegu Assembly', role: 'member', since: null }] }],
    })
    render(<MyApp />)
    expect(await screen.findByText('Led by Ama Mensah')).toBeTruthy()
    expect(screen.getByText('Ushering', { exact: false })).toBeTruthy()
  })

  it('plays what is live and opens a sermon from the list', async () => {
    window.history.replaceState({}, '', '/my/watch')
    server({
      'GET /my-api/info': [200, info],
      'GET /my-api/auth/me': [200, kofi],
      'GET /my-api/live': [200, { open: true, listen_url: null, next: [], live: [{ id: 'l1', title: 'Sunday service', place: 'Lamashegu Assembly', starts_at: '2026-12-13T09:00:00Z',
        player: 'https://www.youtube-nocookie.com/embed/zyx', live_cast: false }] }],
      'GET /my-api/sermons': [200, { open: true, more: false, series: [], rows: [{ id: 's1', title: 'Justified by faith', speaker: 'Rev. Mensah', preached_on: '2026-12-06', scripture: 'Romans 5:1-11', series: null }] }],
      'GET /my-api/sermons/s1': [200, { id: 's1', title: 'Justified by faith', speaker: 'Rev. Mensah', preached_on: '2026-12-06', scripture: 'Romans 5:1-11', series: null,
        place: 'Lamashegu Assembly', summary: 'Peace with God', notes: null, player: 'https://www.youtube-nocookie.com/embed/abc', video: null, recording_coming: false }],
    })
    render(<MyApp />)
    expect((await screen.findByTitle('Sunday service')).getAttribute('src')).toBe('https://www.youtube-nocookie.com/embed/zyx')
    fireEvent.click(screen.getByRole('button', { name: /Justified by faith/ }))
    expect(await screen.findByText('Peace with God')).toBeTruthy()
    expect(screen.getByTitle('Justified by faith').getAttribute('src')).toBe('https://www.youtube-nocookie.com/embed/abc')
    expect(screen.getByRole('button', { name: 'Watch' }).getAttribute('aria-current')).toBe('page')
  })
})
