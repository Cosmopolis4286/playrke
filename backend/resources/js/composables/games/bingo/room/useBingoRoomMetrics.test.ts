import { describe, it, expect, vi, beforeEach } from 'vitest'

const get = vi.fn()
vi.mock('@/js/plugins/axios', () => ({ default: { get: (...a: unknown[]) => get(...a) } }))

import { useBingoRoomMetrics } from './useBingoRoomMetrics'
import { channelLabel, formatDuration, funnelSourceLabel, purchaseAttemptLabel } from '@js/types/games/bingo/report/player-metrics'

describe('useBingoRoomMetrics', () => {
  beforeEach(() => get.mockReset())

  it('carga cartones, jugadores e intentos de la sala una sola vez', async () => {
    get.mockImplementation((url: string) => Promise.resolve({ data: { url } }))
    const m = useBingoRoomMetrics(() => 'abc')

    await m.load()
    await m.load()

    expect(get).toHaveBeenCalledTimes(8)
    expect(get).toHaveBeenCalledWith('/bingo-rooms/abc/cards/custom-stats')
    expect(get).toHaveBeenCalledWith('/bingo-rooms/abc/players/metrics')
    expect(get).toHaveBeenCalledWith('/bingo-rooms/abc/purchase-attempts')
    expect(get).toHaveBeenCalledWith('/bingo-rooms/abc/funnel')
    expect(get).toHaveBeenCalledWith('/bingo-rooms/abc/stats')
    expect(get).toHaveBeenCalledWith('/bingo-rooms/abc/near-wins')
    expect(get).toHaveBeenCalledWith('/bingo-rooms/abc/prize-payouts')
    expect(get).toHaveBeenCalledWith('/bingo-rooms/abc/config-changes')
    expect(m.loaded.value).toBe(true)
  })

  it('muestra el error y permite reintentar con force', async () => {
    get.mockRejectedValue(new Error('red'))
    const m = useBingoRoomMetrics(() => 1)

    await m.load()
    expect(m.error.value).not.toBeNull()
    expect(m.loaded.value).toBe(false)

    get.mockResolvedValue({ data: {} })
    await m.load(true)
    expect(m.error.value).toBeNull()
    expect(m.loaded.value).toBe(true)
  })

  it('la sala sin cerrar (stats 404) no es un error: el resto de métricas carga igual', async () => {
    get.mockImplementation((url: string) => {
      return String(url ?? '').endsWith('/stats') ? Promise.reject(new Error('404')) : Promise.resolve({ data: { url } })
    })
    const m = useBingoRoomMetrics(() => 'abc')

    await m.load()

    expect(m.error.value).toBeNull()
    expect(m.loaded.value).toBe(true)
    expect(m.stats.value).toBeNull()
    expect(m.funnel.value).not.toBeNull()
  })

  it('formatea duraciones', () => {
    expect(formatDuration(0)).toBe('0 s')
    expect(formatDuration(90)).toBe('1 min 30 s')
    expect(formatDuration(120)).toBe('2 min')
    expect(formatDuration(3725)).toBe('1 h 2 min')
    expect(formatDuration(null)).toBe('0 s')
  })

  it('traduce los motivos conocidos y deja el código de los desconocidos', () => {
    expect(purchaseAttemptLabel('BINGO_CARD_INSUFFICIENT_BALANCE')).toBe('Saldo insuficiente')
    expect(purchaseAttemptLabel('OTRO_CODIGO')).toBe('OTRO_CODIGO')
    expect(funnelSourceLabel('code')).toBe('Código de sala')
    expect(channelLabel('mobile')).toBe('Móvil')
    expect(channelLabel('xyz')).toBe('xyz')
  })
})
