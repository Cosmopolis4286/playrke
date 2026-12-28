/* Service worker de PlayRKE: solo muestra notificaciones push y abre la página indicada. No cachea nada. */
self.addEventListener('install', () => self.skipWaiting())
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()))

self.addEventListener('push', (event) => {
  let data = {}
  try {
    data = event.data ? event.data.json() : {}
  } catch (e) {
    data = {}
  }
  const title = String(data.title || 'PlayRKE').slice(0, 100)
  event.waitUntil(
    self.registration.showNotification(title, {
      body: String(data.body || '').slice(0, 200),
      tag: data.tag ? String(data.tag) : undefined,
      data: { url: typeof data.url === 'string' ? data.url : '/' },
      icon: '/favicon.ico'
    })
  )
})

self.addEventListener('notificationclick', (event) => {
  event.notification.close()
  // Solo páginas del propio sitio: nunca se abre una URL externa desde el aviso.
  const target = new URL((event.notification.data && event.notification.data.url) || '/', self.location.origin)
  if (target.origin !== self.location.origin) return
  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
      for (const client of list) {
        if ('focus' in client) {
          if ('navigate' in client) client.navigate(target.href)
          return client.focus()
        }
      }
      return self.clients.openWindow(target.href)
    })
  )
})
