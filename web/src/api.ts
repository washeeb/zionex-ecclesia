import { inputAge, missed, reached } from '@washeeb/zionex-office-ui'

// The back office talks JSON to Laravel on the same origin, with the session cookie. Laravel puts the CSRF token in
// the XSRF-TOKEN cookie; every change sends it back as a header. Every request also says how long ago the person last
// clicked or typed (X-Zx-Input-Age), so the bell's own checks never keep an idle support or IT session alive.

export class ApiError extends Error {
  constructor(public status: number, message: string, public data: Record<string, unknown> = {}) {
    super(message)
  }
}

/** Told when the server signs the person out for being idle (the app then shows the sign-in page with the reason). */
export const SIGNED_OUT = 'ecclesia-signed-out'

function xsrf(): string | undefined {
  const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)
  return m ? decodeURIComponent(m[1]) : undefined
}

/** `background`: the bell and other checks the person did not ask for (a lost connection is then told quietly). */
export async function api<T = unknown>(method: string, path: string, body?: unknown, background = false): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
  const token = xsrf()
  if (token) headers['X-XSRF-TOKEN'] = token
  const age = inputAge()
  if (age !== null) headers['X-Zx-Input-Age'] = String(age)
  let payload: BodyInit | undefined
  if (body instanceof FormData) payload = body
  else if (body !== undefined) {
    headers['Content-Type'] = 'application/json'
    payload = JSON.stringify(body)
  }
  let res: Response
  try {
    res = await fetch(path, { method, headers, body: payload, credentials: 'same-origin' })
  } catch {
    missed(background)
    throw new ApiError(0, 'The server could not be reached. Check the connection and try again.')
  }
  reached()
  const text = await res.text()
  let data: Record<string, unknown> = {}
  try {
    data = text ? (JSON.parse(text) as Record<string, unknown>) : {}
  } catch { /* not JSON (a proxy's error page): the status says enough */ }
  if (!res.ok) {
    if (res.status === 419) throw new ApiError(419, 'The page was open too long. Reload it and try again.', data)
    if (res.status === 401 && data.signed_out_idle) window.dispatchEvent(new CustomEvent(SIGNED_OUT, { detail: data.message }))
    throw new ApiError(res.status, messageOf(data, res.status), data)
  }
  return data as T
}

/** The first message Laravel gave: a validation error, a broken rule, or a plain one by status. */
export function messageOf(data: Record<string, unknown>, status: number): string {
  const errors = data.errors as Record<string, string[]> | undefined
  if (errors) {
    const first = Object.values(errors)[0]
    if (first?.length) return first[0]
  }
  if (typeof data.message === 'string' && data.message && data.message !== 'Server Error') return data.message
  if (status === 403) return 'You may not do that.'
  if (status >= 500) return 'Something went wrong on the server. Try again; if it keeps happening, tell your administrator.'
  return 'That did not work. Check and try again.'
}

export const get = <T,>(path: string) => api<T>('GET', path)
export const quietly = <T,>(path: string) => api<T>('GET', path, undefined, true)
export const post = <T,>(path: string, body?: unknown) => api<T>('POST', path, body ?? {})
export const patch = <T,>(path: string, body: unknown) => api<T>('PATCH', path, body)
export const put = <T,>(path: string, body: unknown) => api<T>('PUT', path, body)
export const del = <T,>(path: string) => api<T>('DELETE', path)
