import { beforeEach, describe, expect, it, vi } from 'vitest'

const get = vi.fn()
const post = vi.fn()
const put = vi.fn()
const del = vi.fn()
vi.mock('@js/plugins/axios', () => ({
  default: { get: (...a: unknown[]) => get(...a), post: (...a: unknown[]) => post(...a), put: (...a: unknown[]) => put(...a), delete: (...a: unknown[]) => del(...a) }
}))
vi.mock('vue', async (orig) => ({ ...(await orig<typeof import('vue')>()), onBeforeUnmount: vi.fn() }))

import { useTelegramLink } from './useTelegramLink'

const base = { available: true, bot_username: 'bot', linked: false, enabled: false, blocked: false, telegram_username: null, linked_at: null }

describe('useTelegramLink', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    ;[get, post, put, del].forEach(m => m.mockReset())
  })

  it('carga el estado', async () => {
    get.mockResolvedValue({ data: base })
    const t = useTelegramLink()
    await t.load()
    expect(get).toHaveBeenCalledWith('/telegram')
    expect(t.status.value?.linked).toBe(false)
  })

  it('al conectar pide el código y consulta hasta quedar vinculado', async () => {
    post.mockResolvedValue({ data: { success: true, code: 'ABC', deep_link: 'https://t.me/bot?start=ABC', expires_in: 600 } })
    get.mockResolvedValueOnce({ data: base }).mockResolvedValue({ data: { ...base, linked: true, enabled: true } })
    const t = useTelegramLink()
    await t.connect()
    expect(t.deepLink.value).toBe('https://t.me/bot?start=ABC')

    await vi.advanceTimersByTimeAsync(4000)
    expect(t.status.value?.linked).toBe(false)
    await vi.advanceTimersByTimeAsync(4000)
    expect(t.status.value?.linked).toBe(true)
    expect(t.deepLink.value).toBeNull()
  })

  it('muestra un error si el bot no está disponible', async () => {
    post.mockRejectedValue(new Error('503'))
    const t = useTelegramLink()
    await t.connect()
    expect(t.error.value).toBe('Telegram no está disponible por ahora.')
  })

  it('pausa y desconecta', async () => {
    put.mockResolvedValue({ data: { ...base, linked: true, enabled: false } })
    del.mockResolvedValue({ data: base })
    const t = useTelegramLink()
    await t.setEnabled(false)
    expect(put).toHaveBeenCalledWith('/telegram', { enabled: false })
    expect(t.status.value?.enabled).toBe(false)
    await t.disconnect()
    expect(t.status.value?.linked).toBe(false)
  })
})
