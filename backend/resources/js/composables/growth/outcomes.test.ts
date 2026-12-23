import { beforeEach, describe, expect, it, vi } from 'vitest'

const get = vi.fn()
vi.mock('@js/plugins/axios', () => ({ default: { get: (...a: unknown[]) => get(...a) } }))

import { useNotificationStats } from './useNotificationStats'
import { useOutcomes } from './useOutcomes'

describe('notificaciones y resultados', () => {
  beforeEach(() => {
    get.mockReset()
  })

  it('carga las notificaciones del rango', async () => {
    get.mockResolvedValueOnce({ data: { totals: { sent: 3 }, by_type: [] } })
    const n = useNotificationStats()
    await n.load('a', 'b')
    expect(get).toHaveBeenCalledWith('/admin/notifications/stats', { params: { from: 'a', to: 'b' } })
    expect(n.data.value?.totals.sent).toBe(3)
  })

  it('un 403 en un bloque no oculta el otro ni muestra error', async () => {
    get.mockImplementation((url: string) => url.includes('marketplace')
      ? Promise.reject({ response: { status: 403 } })
      : Promise.resolve({ data: { flags: { total: 2 } } }))
    const o = useOutcomes()
    await o.load('a', 'b')
    expect(o.marketplace.value).toBeNull()
    expect(o.marketplaceError.value).toBeNull()
    expect(o.antiCheat.value?.flags.total).toBe(2)
  })

  it('reporta error real distinto de 403', async () => {
    get.mockImplementation(() => Promise.reject({ response: { status: 500 } }))
    const o = useOutcomes()
    await o.load('a', 'b')
    expect(o.marketplaceError.value).toBe('No se pudo cargar el marketplace.')
    expect(o.antiCheatError.value).toBe('No se pudo cargar el anti-trampa.')
  })
})
