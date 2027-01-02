/*
 * Service worker de PlayRKE.
 *
 * 1. Notificaciones push: las muestra y abre la página indicada.
 * 2. App instalable con carga más rápida: guarda SOLO archivos estáticos públicos (los de /build/assets con hash, imágenes,
 *    estilos de plantilla) y una página «sin conexión» para cuando falla la red al navegar.
 *
 * Lo que NO hace, a propósito: no guarda páginas HTML, respuestas de Inertia/JSON, WebSockets ni nada del usuario (saldo,
 * partidas, perfil). Todo eso siempre va a la red: una partida o un saldo viejos serían peores que un aviso de «sin conexión».
 * Para invalidar la caché de estáticos, subir VERSION.
 */
const VERSION = 'v1'
const STATIC_CACHE = `playrke-static-${VERSION}`
const OFFLINE_URL = '/offline.html'
const PRECACHE = [OFFLINE_URL, '/img/logo.png', '/manifest.webmanifest']
const MAX_ENTRIES = 200

// Con nombre de archivo con hash: nunca cambian bajo la misma URL (cache-first).
const IMMUTABLE_PREFIXES = ['/build/assets/']
// Estáticos públicos que pueden cambiar sin hash (se sirven de la caché y se refrescan en segundo plano).
const REVALIDATE_PREFIXES = ['/img/', '/css/', '/js/', '/template/', '/sounds/']
// Imágenes subidas por usuarios: no se guardan.
const NEVER_PREFIXES = ['/img/customer']

self.addEventListener('install', (event) => {
  event.waitUntil(caches.open(STATIC_CACHE).then((cache) => cache.addAll(PRECACHE)).then(() => self.skipWaiting()))
})

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches
      .keys()
      .then((keys) => Promise.all(keys.filter((k) => k.startsWith('playrke-static-') && k !== STATIC_CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  )
})

function startsWithAny(path, prefixes) {
  return prefixes.some((p) => path.startsWith(p))
}

/** Qué hacer con una petición: 'navigate' | 'immutable' | 'revalidate' | null (no tocarla: va directo a la red). */
function strategyFor(request, origin) {
  if (request.method !== 'GET') return null
  const url = new URL(request.url)
  if (url.origin !== origin) return null
  if (request.mode === 'navigate') return 'navigate'
  // Inertia y las llamadas de la app piden JSON/parciales: jamás se guardan.
  if (request.headers.get('X-Inertia') || request.headers.get('X-Requested-With') || (request.headers.get('Accept') || '').includes('application/json')) return null
  if (startsWithAny(url.pathname, NEVER_PREFIXES)) return null
  if (startsWithAny(url.pathname, IMMUTABLE_PREFIXES)) return 'immutable'
  if (startsWithAny(url.pathname, REVALIDATE_PREFIXES)) return 'revalidate'
  return null
}

/** Solo respuestas completas y propias (nada de errores, redirecciones ni respuestas opacas). */
function cacheable(response) {
  return response && response.status === 200 && response.type === 'basic'
}

async function put(request, response) {
  const cache = await caches.open(STATIC_CACHE)
  await cache.put(request, response)
  const keys = await cache.keys()
  // Tope de entradas: se descartan las más antiguas (las keys salen en orden de inserción).
  for (const key of keys.slice(0, Math.max(0, keys.length - MAX_ENTRIES))) await cache.delete(key)
}

async function immutable(request) {
  const hit = await caches.match(request)
  if (hit) return hit
  const response = await fetch(request)
  if (cacheable(response)) await put(request, response.clone())
  return response
}

async function revalidate(request) {
  const hit = await caches.match(request)
  const network = fetch(request)
    .then(async (response) => {
      if (cacheable(response)) await put(request, response.clone())
      return response
    })
    .catch(() => null)
  if (hit) return hit
  return (await network) || Response.error()
}

async function navigate(request) {
  try {
    return await fetch(request)
  } catch (e) {
    return (await caches.match(OFFLINE_URL)) || Response.error()
  }
}

self.addEventListener('fetch', (event) => {
  const strategy = strategyFor(event.request, self.location.origin)
  if (!strategy) return
  if (strategy === 'navigate') event.respondWith(navigate(event.request))
  else if (strategy === 'immutable') event.respondWith(immutable(event.request))
  else event.respondWith(revalidate(event.request))
})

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
      icon: '/img/pwa/icon-192.png'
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
