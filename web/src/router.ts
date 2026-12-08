import { useEffect, useState } from 'react'

// A small router: paths under /app/, the browser's history, no library.
const BASE = '/app'

export function currentPath(): string {
  const p = window.location.pathname.startsWith(BASE) ? window.location.pathname.slice(BASE.length) : window.location.pathname
  return p === '' ? '/' : p
}

export function go(path: string): void {
  if (path === currentPath()) return
  window.history.pushState({}, '', BASE + path)
  window.dispatchEvent(new PopStateEvent('popstate'))
}

export function usePath(): string {
  const [path, setPath] = useState(currentPath())
  useEffect(() => {
    const on = () => setPath(currentPath())
    window.addEventListener('popstate', on)
    return () => window.removeEventListener('popstate', on)
  }, [])
  return path
}
