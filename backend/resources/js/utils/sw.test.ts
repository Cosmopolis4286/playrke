import { beforeEach, describe, expect, it, vi } from 'vitest'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

/**
 * El service worker es un archivo suelto de /public: se carga como texto y se ejecuta con un `self`, `caches` y `fetch`
 * falsos, para probar qué cachea y qué deja pasar a la red.
 */
const source = readFileSync(resolve(__dirname, '../../../public/sw.js'), 'utf8')
const ORIGIN = 'https://playrke.test'

type Listener = (event: Record<string, unknown>) => void

function boot() {
  const listeners: Record<string, Listener> = {}
  const stores = new Map<string, Map<string, Response>>()
  const open = (name: string) => {
    if (!stores.has(name)) stores.set(name, new Map())
    const store = stores.get(name)!
    return {
      addAll: async (urls: string[]) => { for (const u of urls) store.set(new URL(u, ORIGIN).href, new Response('precached')) },
      put: async (req: Request, res: Response) => { store.set(req.url, res) },
      keys: async () => [...store.keys()].map((u) => new Request(u)),
      delete: async (req: Request) => store.delete(req.url)
    }
  }
  const cachesFake = {
    open: async (n: string) => open(n),
    keys: async () => [...stores.keys()],
    delete: async (n: string) => stores.delete(n),
    match: async (req: Request | string) => {
      const url = typeof req === 'string' ? new URL(req, ORIGIN).href : req.url
      for (const s of stores.values()) if (s.has(url)) return s.get(url)!.clone()
      return undefined
    }
  }
  const network = vi.fn(async (_req: Request) => new Response('from-network'))
  const self = {
    location: { origin: ORIGIN },
    addEventListener: (type: string, fn: Listener) => { listeners[type] = fn },
    skipWaiting: vi.fn(),
    clients: { claim: vi.fn() },
    registration: {}
  }
  new Function('self', 'caches', 'fetch', 'Response', 'URL', source)(self, cachesFake, network, Response, URL)

  async function request(url: string, init: { method?: string; headers?: Record<string, string>; mode?: string } = {}) {
    const req = new Request(new URL(url, ORIGIN).href, { method: init.method ?? 'GET', headers: init.headers })
    if (init.mode === 'navigate') Object.defineProperty(req, 'mode', { value: 'navigate' })
    let responded: Promise<Response> | null = null
    listeners.fetch({ request: req, respondWith: (p: Promise<Response>) => { responded = p } })
    return responded ? await (responded as Promise<Response>) : null
  }

  return { listeners, stores, network, request }
}

describe('service worker', () => {
  let sw: ReturnType<typeof boot>
  beforeEach(async () => {
    sw = boot()
    let done: Promise<unknown> = Promise.resolve()
    sw.listeners.install({ waitUntil: (p: Promise<unknown>) => { done = p } })
    await done
  })

  it('precachea la página sin conexión y toma el control de inmediato', async () => {
    expect(sw.stores.get('playrke-static-v1')?.has(`${ORIGIN}/offline.html`)).toBe(true)
  })

  it('los archivos con hash de /build/assets se guardan y después salen de la caché sin ir a la red', async () => {
    expect(await (await sw.request('/build/assets/app-abc123.js'))?.text()).toBe('from-network')
    expect(sw.network).toHaveBeenCalledTimes(1)
    expect(await (await sw.request('/build/assets/app-abc123.js'))?.text()).toBe('from-network')
    expect(sw.network).toHaveBeenCalledTimes(1)
  })

  it('las imágenes públicas salen de la caché y se refrescan en segundo plano', async () => {
    await sw.request('/img/logo.png')
    const again = await sw.request('/img/logo.png')
    expect(again).not.toBeNull()
    await Promise.resolve()
    expect(sw.network).toHaveBeenCalledTimes(2)
  })

  it('no toca lo que no es un estático público: páginas de datos, Inertia, JSON, otros orígenes, POST y archivos de usuario', async () => {
    expect(await sw.request('/wallet/balance')).toBeNull()
    expect(await sw.request('/trivia-game/game/1')).toBeNull()
    expect(await sw.request('/build/assets/x.js', { method: 'POST' })).toBeNull()
    expect(await sw.request('/img/logo.png', { headers: { Accept: 'application/json' } })).toBeNull()
    expect(await sw.request('/stop/games/1', { headers: { 'X-Inertia': 'true' } })).toBeNull()
    expect(await sw.request('/img/customer/123.jpg')).toBeNull()
    expect(await sw.request('https://cdn.example.com/build/assets/a.js')).toBeNull()
    expect(sw.network).not.toHaveBeenCalled()
  })

  it('al navegar sin red muestra la página sin conexión y nunca guarda páginas', async () => {
    sw.network.mockRejectedValueOnce(new TypeError('offline'))
    const res = await sw.request('/dashboard', { mode: 'navigate' })
    expect(await res?.text()).toBe('precached')

    const ok = await sw.request('/dashboard', { mode: 'navigate' })
    expect(await ok?.text()).toBe('from-network')
    const cached = [...(sw.stores.get('playrke-static-v1')?.keys() ?? [])]
    expect(cached.some((u) => u.includes('/dashboard'))).toBe(false)
  })

  it('no guarda respuestas con error', async () => {
    sw.network.mockResolvedValueOnce(new Response('nope', { status: 500 }))
    await sw.request('/build/assets/broken.js')
    expect([...(sw.stores.get('playrke-static-v1')?.keys() ?? [])].some((u) => u.includes('broken'))).toBe(false)
  })

  it('al activarse borra las cachés de versiones anteriores', async () => {
    sw.stores.set('playrke-static-v0', new Map())
    let done: Promise<unknown> = Promise.resolve()
    sw.listeners.activate({ waitUntil: (p: Promise<unknown>) => { done = p } })
    await done
    expect([...sw.stores.keys()]).toEqual(['playrke-static-v1'])
  })
})
