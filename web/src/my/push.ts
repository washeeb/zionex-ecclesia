import { api, get, post } from '../api'

// The church's notifications on this phone (Web Push, part 11a). The service worker is served at /my/sw.js.

export function pushSupported(): boolean {
  return 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window
}

export async function registerWorker(): Promise<ServiceWorkerRegistration | null> {
  if (!('serviceWorker' in navigator)) return null
  try {
    return await navigator.serviceWorker.register('/my/sw.js', { scope: '/my/' })
  } catch {
    return null
  }
}

export async function currentSubscription(): Promise<PushSubscription | null> {
  if (!pushSupported()) return null
  const reg = await navigator.serviceWorker.getRegistration('/my/')
  return reg ? reg.pushManager.getSubscription() : null
}

function keyBytes(base64url: string): Uint8Array<ArrayBuffer> {
  const b64 = (base64url + '='.repeat((4 - (base64url.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/')
  const raw = atob(b64)
  const out = new Uint8Array(new ArrayBuffer(raw.length))
  for (let i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i)
  return out
}

export async function turnOn(): Promise<void> {
  const allowed = await Notification.requestPermission()
  if (allowed !== 'granted') throw new Error('Notifications are blocked for this app. Allow them in the browser\'s settings for this site, then try again.')
  const reg = (await registerWorker()) ?? (() => { throw new Error('This browser cannot show notifications.') })()
  await navigator.serviceWorker.ready
  const { key } = await get<{ key: string }>('/my-api/push/key')
  const sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(key) })
  await post('/my-api/push/subscriptions', sub.toJSON())
}

export async function turnOff(): Promise<void> {
  const sub = await currentSubscription()
  if (!sub) return
  await api('DELETE', '/my-api/push/subscriptions', { endpoint: sub.endpoint })
  await sub.unsubscribe()
}
