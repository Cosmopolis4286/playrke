import { beforeEach, describe, expect, it, vi } from 'vitest'

const get = vi.fn()
vi.mock('@js/plugins/axios', () => ({ default: { get: (...a: unknown[]) => get(...a) } }))

import { useTriviaMetrics } from './useTriviaMetrics'

describe('useTriviaMetrics', () => {
  beforeEach(() => {
    get.mockReset()
  })

  it('carga los doce bloques con el rango', async () => {
    get.mockImplementation((url: string) => Promise.resolve({ data: { url } }))
    const m = useTriviaMetrics()
    await m.load('2026-12-01', '2026-12-31')
    expect(get).toHaveBeenCalledWith('/trivia/metrics/questions', { params: { from: '2026-12-01', to: '2026-12-31' } })
    expect(get).toHaveBeenCalledTimes(12)
    expect(get).toHaveBeenCalledWith('/trivia/metrics/responsible-gaming', { params: { from: '2026-12-01', to: '2026-12-31' } })
    expect(get).toHaveBeenCalledWith('/trivia/metrics/pvp', { params: { from: '2026-12-01', to: '2026-12-31' } })
    expect(get).toHaveBeenCalledWith('/trivia/metrics/peak-hours', { params: { from: '2026-12-01', to: '2026-12-31' } })
    expect(get).toHaveBeenCalledWith('/trivia/metrics/powerups', { params: { from: '2026-12-01', to: '2026-12-31' } })
    expect(m.economy.value).toEqual({ url: '/trivia/metrics/economy' })
    expect(m.loading.value).toBe(false)
  })

  it('un bloque que falla no oculta los demás', async () => {
    get.mockImplementation((url: string) => url.includes('funnel')
      ? Promise.reject(new Error('x'))
      : Promise.resolve({ data: { ok: true } }))
    const m = useTriviaMetrics()
    await m.load('a', 'b')
    expect(m.funnel.value).toBeNull()
    expect(m.errors.value.funnel).toBe('No se pudo cargar este bloque.')
    expect(m.questions.value).toEqual({ ok: true })
    expect(m.errors.value.questions).toBeNull()
  })
})
