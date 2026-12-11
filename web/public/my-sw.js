// The member app's service worker (part 11a), served at /my/sw.js so it looks after /my/ only. It shows the church's
// notifications (Web Push) and opens the page a notification points to. It keeps nothing offline yet.
self.addEventListener('install', () => self.skipWaiting())
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()))

self.addEventListener('push', (event) => {
  let data = {}
  try {
    data = event.data ? event.data.json() : {}
  } catch {
    data = { title: event.data ? event.data.text() : '' }
  }
  const url = typeof data.url === 'string' && data.url.startsWith('/my/') ? data.url : '/my/'
  event.waitUntil(self.registration.showNotification(data.title || 'Your church', {
    body: data.body || '', tag: data.tag || 'church', data: { url }, icon: '/app-build/icon-192.png', badge: '/app-build/favicon-32.png',
  }))
})

self.addEventListener('notificationclick', (event) => {
  event.notification.close()
  const url = (event.notification.data && event.notification.data.url) || '/my/'
  event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((open) => {
    for (const c of open) {
      if (new URL(c.url).pathname.startsWith('/my/') && 'focus' in c) {
        c.navigate(url)
        return c.focus()
      }
    }
    return self.clients.openWindow(url)
  }))
})
