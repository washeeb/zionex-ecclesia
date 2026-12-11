import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from './App'

// Part 10a screens: live services and sermons.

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

const me = { id: '1', name: 'Deacon Kofi', email: 'kofi@example.test', must_set_up_two_step: false, must_change_password: false, two_step: [], passkeys: 0, roles: [] }
const shell = { church: { name: 'Grace Chapel International', short_name: 'GCI', code: 'GCI', has_logo: false }, menu: { tabs: [], create: [] },
  prefs: { look: 'side', appearance: 'light', favourites: [], portal: null }, todo: { count: 0, url: '/todo' }, can_let_support_connect: false, idle_minutes: 0 }
const base: Record<string, Reply> = {
  'GET /api/public': [200, { installed: true, name: 'Grace Chapel International', short_name: 'GCI', has_logo: false, product: 'ZionEX Zoe' }],
  'GET /auth/me': [200, me],
  'GET /api/account/access': [200, { permissions: [], church_wide: [], rank: 0 }],
  'GET /api/licence': [200, { state: 'active', read_only: false, message: null, days_left: 300 }],
  'GET /api/notifications': [200, { unread: 0, items: [] }],
  'GET /api/shell': [200, shell],
}

const options = {
  places: [{ id: 'a1', name: 'Lamashegu Assembly' }], series: [{ id: 'r1', name: 'Romans', description: null, is_active: true }],
  providers: { youtube: 'YouTube', cloudflare: 'Cloudflare Stream', mux: 'Mux' }, statuses: { scheduled: 'Coming up', live: 'Live now', ended: 'Ended', cancelled: 'Called off' },
  settings: { public_pages: false, cloudflare_code: null, intro: null }, can_wide: true, public_url: 'http://zoe.test/watch',
  stream: { provider: null, ready: false, youtube_privacy: 'public', channel: null, youtube_connected: false, youtube_redirect: 'http://zoe.test/api/media/youtube/callback', keys: {}, plain: ['account_id', 'token_id', 'client_id'],
    key_labels: { cloudflare: { account_id: 'Account ID', api_token: 'API token (with Stream: Edit)' }, mux: { token_id: 'Access token ID', token_secret: 'Secret key' },
      youtube: { client_id: 'OAuth client ID', client_secret: 'OAuth client secret' } } },
}
const muxReady = { ...options, stream: { ...options.stream, provider: 'mux', ready: true, keys: { token_id: { set: true, value: 'tid' }, token_secret: { set: true, value: null } } } }
const L = '0190a000-0000-7000-8000-0000000000c1'
const stream = { id: L, title: 'Sunday service', starts_at: '2026-12-13T09:00:00+00:00', status: 'scheduled', provider: 'youtube', unit: { id: 'a1', name: 'Lamashegu Assembly' },
  went_live_at: null, ended_at: null, sermon_id: null, link: 'https://www.youtube.com/watch?v=abcDEF12345', playable: true, made_by_zoe: false, ingest_url: null, provider_note: null }
const SID = '0190a000-0000-7000-8000-0000000000d1'
const sermon = { id: SID, title: 'Justified by faith', preached_on: '2026-12-06', speaker: 'Rev. Mensah', scripture: 'Romans 5:1-11', unit: { id: 'a1', name: 'Lamashegu Assembly' },
  series: { id: 'r1', name: 'Romans' }, video_provider: 'youtube', has_video: true, is_published: true, summary: 'Peace with God.', notes: 'One\nTwo', speaker_member_id: null,
  video: 'https://www.youtube.com/watch?v=abcDEF12345', embed: 'https://www.youtube-nocookie.com/embed/abcDEF12345?rel=0', public_url: 'http://zoe.test/sermons/' + SID }

afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState({}, '', '/') })

describe('live services', () => {
  it('goes live from the list', async () => {
    window.history.replaceState({}, '', '/app/live')
    sessionStorage.clear()
    const sent = server({ ...base, 'GET /api/media/options': [200, options], 'GET /api/live': [200, { rows: [stream] }], [`POST /api/live/${L}/live`]: [200, { ok: true }] })
    render(<App />)
    expect(await screen.findByText('Sunday service')).toBeTruthy()
    expect(screen.getByText('The public watch page is shut.')).toBeTruthy()
    fireEvent.click(screen.getByRole('button', { name: 'Go live' }))
    await waitFor(() => expect(sent.some((r) => r.method === 'POST' && r.path === `/api/live/${L}/live`)).toBe(true))
  })

  it('schedules a live service from a pasted link', async () => {
    window.history.replaceState({}, '', '/app/live')
    sessionStorage.clear()
    const sent = server({ ...base, 'GET /api/media/options': [200, options], 'GET /api/live': [200, { rows: [] }], 'POST /api/live': [201, { id: L }] })
    render(<App />)
    fireEvent.click(await screen.findByRole('button', { name: 'Schedule a live service' }))
    fireEvent.change(await screen.findByLabelText(/^Starts/), { target: { value: '2026-12-13T09:00' } })
    fireEvent.change(screen.getByLabelText(/^Link/), { target: { value: 'https://youtu.be/abcDEF12345' } })
    fireEvent.click(await screen.findByText('Schedule it', { selector: 'button' }))
    await waitFor(() => expect(sent.some((r) => r.method === 'POST' && r.path === '/api/live')).toBe(true))
    const body = sent.find((r) => r.method === 'POST' && r.path === '/api/live')!.body as Record<string, string>
    expect(body).toMatchObject({ unit_id: 'a1', title: 'Sunday service', provider: 'youtube', source: 'https://youtu.be/abcDEF12345' })
    expect(body.starts_at).toMatch(/^2026-12-1[23]T/)
  })

  it('opens the public pages from the settings', async () => {
    window.history.replaceState({}, '', '/app/live')
    sessionStorage.clear()
    const sent = server({ ...base, 'GET /api/media/options': [200, options], 'GET /api/live': [200, { rows: [] }], 'PUT /api/media/settings': [200, { ok: true }] })
    render(<App />)
    fireEvent.click(await screen.findByRole('button', { name: 'Public pages…' }))
    fireEvent.click(await screen.findByLabelText('Open the pages'))
    fireEvent.click(await screen.findByText('Save', { selector: 'button' }))
    await waitFor(() => expect(sent.find((r) => r.method === 'PUT')?.body).toMatchObject({ public_pages: true }))
  })
})

describe('Zoe setting streams up with the provider', () => {
  it('schedules a live service that Zoe sets up, with no link to paste', async () => {
    window.history.replaceState({}, '', '/app/live')
    sessionStorage.clear()
    const sent = server({ ...base, 'GET /api/media/options': [200, muxReady], 'GET /api/live': [200, { rows: [], can_make: true }], 'POST /api/live': [201, { id: L }] })
    render(<App />)
    fireEvent.click(await screen.findByRole('button', { name: 'Schedule a live service' }))
    expect(await screen.findByLabelText('Zoe sets the stream up on Mux')).toBeTruthy()
    expect(screen.queryByLabelText(/^Link/)).toBeNull()
    fireEvent.change(screen.getByLabelText(/^Starts/), { target: { value: '2026-12-13T09:00' } })
    fireEvent.click(await screen.findByText('Schedule it', { selector: 'button' }))
    await waitFor(() => expect(sent.find((r) => r.method === 'POST' && r.path === '/api/live')?.body).toMatchObject({ make: true, title: 'Sunday service' }))
    expect(sent.find((r) => r.method === 'POST' && r.path === '/api/live')!.body).not.toHaveProperty('source')
  })

  it('saves the provider keys, sending an empty secret to keep the saved one', async () => {
    window.history.replaceState({}, '', '/app/live')
    sessionStorage.clear()
    const sent = server({ ...base, 'GET /api/media/options': [200, muxReady], 'GET /api/live': [200, { rows: [], can_make: true }], 'PUT /api/media/stream-settings': [200, { ok: true }] })
    render(<App />)
    fireEvent.click(await screen.findByRole('button', { name: 'Stream provider…' }))
    expect((await screen.findByLabelText(/^Access token ID/) as HTMLInputElement).value).toBe('tid')
    expect((screen.getByLabelText(/^Secret key/) as HTMLInputElement).value).toBe('')
    fireEvent.click(await screen.findByText('Save', { selector: 'button' }))
    await waitFor(() => expect(sent.find((r) => r.method === 'PUT')?.body).toMatchObject({ stream_provider: 'mux', keys: { token_id: 'tid' } }))
  })

  it('shows the server and key for the streaming software', async () => {
    window.history.replaceState({}, '', '/app/live')
    sessionStorage.clear()
    const made = { ...stream, provider: 'mux', made_by_zoe: true, ingest_url: 'rtmps://global-live.mux.com:443/app' }
    server({ ...base, 'GET /api/media/options': [200, muxReady], 'GET /api/live': [200, { rows: [made], can_make: true }],
      [`GET /api/live/${L}/key`]: [200, { ingest_url: 'rtmps://global-live.mux.com:443/app', stream_key: 'mux-key-1' }] })
    render(<App />)
    fireEvent.click(await screen.findByRole('button', { name: 'Server and key' }))
    const key = await screen.findByLabelText('Stream key') as HTMLInputElement
    await waitFor(() => expect(key.value).toBe('mux-key-1'))
    expect(key.type).toBe('password')
    fireEvent.click(screen.getByRole('button', { name: 'Show the key' }))
    expect(key.type).toBe('text')
  })
})

describe('sermons', () => {
  it('lists sermons with what is public marked', async () => {
    window.history.replaceState({}, '', '/app/sermons')
    sessionStorage.clear()
    server({ ...base, 'GET /api/media/options': [200, options], 'GET /api/sermons': [200, { rows: [sermon, { ...sermon, id: 'x', title: 'Draft', is_published: false, has_video: false }], total: 2 }] })
    render(<App />)
    expect(await screen.findByText('Justified by faith')).toBeTruthy()
    expect(screen.getByText('Not public')).toBeTruthy()
    expect(screen.getByText('No recording')).toBeTruthy()
  })

  it('shows one sermon with its recording and notes', async () => {
    window.history.replaceState({}, '', `/app/sermons/${SID}`)
    sessionStorage.clear()
    server({ ...base, 'GET /api/media/options': [200, options], [`GET /api/sermons/${SID}`]: [200, sermon] })
    render(<App />)
    expect((await screen.findByTitle('Justified by faith')).getAttribute('src')).toContain('youtube-nocookie.com/embed/abcDEF12345')
    expect(screen.getByText('Romans 5:1-11')).toBeTruthy()
    expect(screen.getByText('Its public page')).toBeTruthy()
  })
})

// Part 10d: the church's own media server and the live cast.
describe('own media server and live cast', () => {
  const own = { ...options, stream: { ...options.stream, provider: 'own', ready: true, own_defaults: { playback_url: 'http://127.0.0.1:9996', api_url: 'http://127.0.0.1:9997' },
    own_auth_url: 'http://zoe.test/media/own/auth', own_config: 'authMethod: http\nauthHTTPAddress: http://zoe.test/media/own/auth',
    plain: ['account_id', 'token_id', 'client_id', 'hls_url', 'rtmp_url', 'playback_url', 'api_url'],
    key_labels: { ...options.stream.key_labels, own: { hls_url: 'Player address (https://…)', rtmp_url: 'Address for the streaming software (rtmp://…)',
      playback_url: 'Recordings address, as Zoe reaches it', api_url: 'Control address, as Zoe reaches it' } },
    keys: { hls_url: { set: true, value: 'https://live.grace.test' }, rtmp_url: { set: true, value: 'rtmp://live.grace.test' },
      playback_url: { set: true, value: 'http://127.0.0.1:9996' }, api_url: { set: true, value: 'http://127.0.0.1:9997' } } } }

  it('fills in the usual addresses for a new media server, and gives the lines for mediamtx.yml once saved', async () => {
    window.history.replaceState({}, '', '/app/live')
    sessionStorage.clear()
    const none = { ...options, stream: { ...own.stream, provider: null, ready: false, own_config: null, keys: {} } }
    server({ ...base, 'GET /api/media/options': [200, none], 'GET /api/live': [200, { rows: [], can_make: false }] })
    render(<App />)
    fireEvent.click(await screen.findByRole('button', { name: 'Stream provider…' }))
    fireEvent.change(await screen.findByLabelText(/^Provider/), { target: { value: 'own' } })
    expect((await screen.findByLabelText(/^Recordings address/) as HTMLInputElement).value).toBe('http://127.0.0.1:9996')
    expect(screen.queryByText('For mediamtx.yml')).toBeNull() // not saved yet
    cleanup()

    server({ ...base, 'GET /api/media/options': [200, own], 'GET /api/live': [200, { rows: [], can_make: true }] })
    render(<App />)
    fireEvent.click(await screen.findByRole('button', { name: 'Stream provider…' }))
    expect(((await screen.findByLabelText(/^For mediamtx.yml/)) as HTMLTextAreaElement).value).toContain('authMethod: http')
    expect((screen.getByLabelText(/^Player address/) as HTMLInputElement).type).toBe('text')
  })

  it('marks a live service as a live cast when the church has live audio', async () => {
    window.history.replaceState({}, '', '/app/live')
    sessionStorage.clear()
    const withAudio = { ...own, settings: { ...options.settings, listen_url: 'https://radio.grace.test/live', listen_type: 'audio/mpeg' }, listen_page: 'http://zoe.test/listen' }
    const sent = server({ ...base, 'GET /api/media/options': [200, withAudio], 'GET /api/live': [200, { rows: [], can_make: true }], 'POST /api/live': [201, { id: L }] })
    render(<App />)
    fireEvent.click(await screen.findByRole('button', { name: 'Schedule a live service' }))
    expect(await screen.findByText("Zoe sets the stream up on the church's own media server")).toBeTruthy()
    expect((await screen.findByLabelText(/Also a live cast/) as HTMLInputElement).checked).toBe(true)
    fireEvent.change(await screen.findByLabelText(/^Starts/), { target: { value: '2026-12-13T09:00' } })
    fireEvent.click(await screen.findByText('Schedule it', { selector: 'button' }))
    await waitFor(() => expect(sent.find((r) => r.method === 'POST' && r.path === '/api/live')?.body).toMatchObject({ make: true, live_cast: true }))
  })

  it('plays a recording kept from the media server, and fetches again one that failed', async () => {
    window.history.replaceState({}, '', `/app/sermons/${SID}`)
    sessionStorage.clear()
    const kept = { ...sermon, video_provider: 'own', video: null, embed: null, file_url: `http://zoe.test/api/sermons/${SID}/video.mp4`, recording_note: null }
    server({ ...base, 'GET /api/media/options': [200, own], [`GET /api/sermons/${SID}`]: [200, kept] })
    const { container } = render(<App />)
    await screen.findByText('Romans 5:1-11')
    expect(container.querySelector('video')?.getAttribute('src')).toBe(`http://zoe.test/api/sermons/${SID}/video.mp4`)
    cleanup()

    const failed = { ...kept, file_url: null, recording_note: 'The media server refused while fetching the recording (answer 500).' }
    const sent = server({ ...base, 'GET /api/media/options': [200, own], [`GET /api/sermons/${SID}`]: [200, failed], [`POST /api/sermons/${SID}/fetch-recording`]: [200, { ok: true }] })
    render(<App />)
    expect(await screen.findByText(/refused while fetching/)).toBeTruthy()
    fireEvent.click(await screen.findByText('Fetch it again', { selector: 'button' }))
    await waitFor(() => expect(sent.some((r) => r.method === 'POST' && r.path === `/api/sermons/${SID}/fetch-recording`)).toBe(true))
  })
})

describe('file storage', () => {
  const labels = { endpoint: 'Service address (empty for Amazon S3)', region: 'Region', bucket: 'Bucket', key: 'Access key ID', secret: 'Secret access key' }
  const storage = (over: object = {}) => ({ file_storage: 'server', ready: false, note: null, labels, plain: ['endpoint', 'region', 'bucket', 'key'],
    files: { server: { files: 2, bytes: 52428800 }, cloud: { files: 0, bytes: 0 } }, keys: {}, ...over })

  it('chooses the cloud storage, saves its details and checks it', async () => {
    window.history.replaceState({}, '', '/app/live')
    sessionStorage.clear()
    const sent = server({ ...base, 'GET /api/media/options': [200, { ...options, storage: storage() }], 'GET /api/live': [200, { rows: [] }],
      'PUT /api/media/file-storage': [200, { ok: true }], 'POST /api/media/file-storage/check': [200, { message: 'The cloud storage works: a test file was written.' }] })
    render(<App />)
    fireEvent.click(await screen.findByText('File storage…', { selector: 'button' }))
    expect(await screen.findByText(/On this server: 2 files \(50 MB\)/)).toBeTruthy()
    expect(screen.queryByLabelText(/^Bucket/)).toBeNull() // the details appear once the cloud is chosen
    fireEvent.click(screen.getByLabelText("In the church's cloud storage"))
    fireEvent.change(await screen.findByLabelText(/^Service address/), { target: { value: 'https://acc.r2.cloudflarestorage.com' } })
    fireEvent.change(screen.getByLabelText(/^Region/), { target: { value: 'auto' } })
    fireEvent.change(screen.getByLabelText(/^Bucket/), { target: { value: 'grace-media' } })
    fireEvent.change(screen.getByLabelText(/^Access key ID/), { target: { value: 'AKID' } })
    fireEvent.change(screen.getByLabelText(/^Secret access key/), { target: { value: 's3cret' } })
    expect((screen.getByLabelText(/^Secret access key/) as HTMLInputElement).type).toBe('password')
    fireEvent.click(screen.getByText('Save and check', { selector: 'button' }))
    expect(await screen.findByText('The cloud storage works: a test file was written.')).toBeTruthy()
    expect(sent.find((r) => r.method === 'PUT' && r.path === '/api/media/file-storage')!.body).toEqual({ file_storage: 'cloud',
      keys: { endpoint: 'https://acc.r2.cloudflarestorage.com', region: 'auto', bucket: 'grace-media', key: 'AKID', secret: 's3cret' } })
  })

  it('moves the files on this server to the cloud storage once it is chosen', async () => {
    window.history.replaceState({}, '', '/app/live')
    sessionStorage.clear()
    const ready = storage({ file_storage: 'cloud', ready: true, keys: { region: { set: true, value: 'auto' }, bucket: { set: true, value: 'grace-media' },
      key: { set: true, value: 'AKID' }, secret: { set: true, value: null } } })
    const sent = server({ ...base, 'GET /api/media/options': [200, { ...options, storage: ready }], 'GET /api/live': [200, { rows: [] }],
      'POST /api/media/file-storage/move': [200, { ok: true }] })
    render(<App />)
    fireEvent.click(await screen.findByText('File storage…', { selector: 'button' }))
    expect(await screen.findByPlaceholderText('••••••••')).toBeTruthy() // the saved secret is not shown back
    fireEvent.click(await screen.findByText('Move 2 files (50 MB) to the cloud storage', { selector: 'button' }))
    await waitFor(() => expect(sent.some((r) => r.method === 'POST' && r.path === '/api/media/file-storage/move')).toBe(true))
  })
})
