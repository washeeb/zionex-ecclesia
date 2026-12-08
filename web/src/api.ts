// The back office talks JSON to Laravel on the same origin, with the session cookie. Laravel puts the CSRF token in
// the XSRF-TOKEN cookie; every change sends it back as a header.

export class ApiError extends Error {
  constructor(public status: number, message: string, public data: Record<string, unknown> = {}) {
    super(message)
  }
}

function xsrf(): string | undefined {
  const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)
  return m ? decodeURIComponent(m[1]) : undefined
}

export async function api<T = unknown>(method: string, path: string, body?: unknown): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
  const token = xsrf()
  if (token) headers['X-XSRF-TOKEN'] = token
  let payload: BodyInit | undefined
  if (body instanceof FormData) payload = body
  else if (body !== undefined) {
    headers['Content-Type'] = 'application/json'
    payload = JSON.stringify(body)
  }
  const res = await fetch(path, { method, headers, body: payload, credentials: 'same-origin' })
  const text = await res.text()
  const data = text ? (JSON.parse(text) as Record<string, unknown>) : {}
  if (!res.ok) {
    if (res.status === 419) throw new ApiError(419, 'The page was open too long. Reload it and try again.', data)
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
export const post = <T,>(path: string, body?: unknown) => api<T>('POST', path, body ?? {})
export const patch = <T,>(path: string, body: unknown) => api<T>('PATCH', path, body)
export const put = <T,>(path: string, body: unknown) => api<T>('PUT', path, body)
export const del = <T,>(path: string) => api<T>('DELETE', path)
