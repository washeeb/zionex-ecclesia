import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from './App'

// Part 10c screens: the podcast.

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

const settings = { mode: 'zoe', is_open: false, title: 'Grace Chapel Sermons', author: 'Grace Chapel', description: 'Sundays', language: 'en', category: 'Religion & Spirituality',
  subcategory: 'Christianity', explicit: false, owner_name: null, owner_email: 'p@example.test', host_feed_url: null, apple_url: null, spotify_url: null, other_url: null, has_artwork: true }
const podcast = {
  settings, categories: { 'Religion & Spirituality': ['Christianity', 'Religion'] }, feed_url: 'http://zoe.test/podcast/feed.xml', page_url: 'http://zoe.test/podcast',
  artwork_url: 'http://zoe.test/podcast/artwork?v=2', upload_limit_bytes: 50 * 1024 * 1024, upload_wanted_bytes: 200 * 1024 * 1024,
  sermons: [{ id: 's1', title: 'Grace and truth', preached_on: '2026-12-06', speaker: 'Rev. Mensah' }],
  episodes: [{ id: 'e1', title: 'Grace and truth', description: null, sermon: { id: 's1', title: 'Grace and truth' }, duration_seconds: 1834, audio_bytes: 20 * 1024 * 1024,
    season: null, episode: 1, is_published: true, published_at: '2026-12-07T10:00:00+00:00', audio_url: 'http://zoe.test/podcast/audio/e1.mp3' }],
}

afterEach(() => { cleanup(); vi.unstubAllGlobals(); window.history.replaceState({}, '', '/') })

describe('podcast', () => {
  it('shows the feed address and the episodes', async () => {
    window.history.replaceState({}, '', '/app/podcast')
    sessionStorage.clear()
    server({ ...base, 'GET /api/podcast': [200, podcast] })
    render(<App />)
    expect(await screen.findByText('http://zoe.test/podcast/feed.xml')).toBeTruthy()
    expect(screen.getByText('30:34')).toBeTruthy()
    expect(screen.getByText('20 MB')).toBeTruthy()
    expect(screen.getByText('Shut')).toBeTruthy()
    expect(screen.getByText('This server takes uploads up to 50 MB only')).toBeTruthy() // below Zoe's 200 MB
  })

  it('refuses a file larger than the server takes, before sending it', async () => {
    window.history.replaceState({}, '', '/app/podcast')
    sessionStorage.clear()
    const sent = server({ ...base, 'GET /api/podcast': [200, podcast] })
    render(<App />)
    fireEvent.click(await screen.findByRole('button', { name: 'Add an episode' }))
    const big = new File(['x'], 'long.mp3', { type: 'audio/mpeg' })
    Object.defineProperty(big, 'size', { value: 80 * 1024 * 1024 })
    fireEvent.change(await screen.findByLabelText('Audio file'), { target: { files: [big] } })
    fireEvent.click(await screen.findByText('Add it', { selector: 'button' }))
    expect(await screen.findByText(/this server takes up to 50 MB/)).toBeTruthy()
    expect(sent.some((r) => r.method === 'POST')).toBe(false)
  })

  it('sends an episode with its audio and the sermon it comes from', async () => {
    window.history.replaceState({}, '', '/app/podcast')
    sessionStorage.clear()
    const forms: FormData[] = []
    const routes: Record<string, Reply> = { ...base, 'GET /api/podcast': [200, podcast], 'POST /api/podcast/episodes': [201, { id: 'e2' }] }
    vi.stubGlobal('fetch', vi.fn(async (path: string, init: RequestInit) => {
      const method = init?.method ?? 'GET'
      if (init?.body instanceof FormData) forms.push(init.body)
      const [status, body] = routes[`${method} ${path}`] ?? routes[`${method} ${path.split('?')[0]}`] ?? [404, { message: 'Not found' }]
      return new Response(JSON.stringify(body), { status })
    }))
    // jsdom cannot play audio, so its length is not read here.
    const createObjectURL = URL.createObjectURL
    Object.defineProperty(URL, 'createObjectURL', { value: undefined, configurable: true })
    render(<App />)
    fireEvent.click(await screen.findByRole('button', { name: 'Add an episode' }))
    fireEvent.change(await screen.findByLabelText('Audio file'), { target: { files: [new File(['ID3'], 'grace.mp3', { type: 'audio/mpeg' })] } })
    fireEvent.change(screen.getByLabelText(/^From a sermon/), { target: { value: 's1' } })
    fireEvent.click(await screen.findByText('Add it', { selector: 'button' }))
    await waitFor(() => expect(forms.length).toBe(1))
    expect(forms[0].get('sermon_id')).toBe('s1')
    expect(forms[0].get('is_published')).toBe('1')
    expect((forms[0].get('audio') as File).name).toBe('grace.mp3')
    Object.defineProperty(URL, 'createObjectURL', { value: createObjectURL, configurable: true })
  })
})
