import { beforeEach, describe, expect, it, vi } from 'vitest'

const get = vi.fn()
vi.mock('@js/plugins/axios', () => ({ default: { get: (...a: unknown[]) => get(...a) } }))

import { useWalletLiability } from './useWalletLiability'
import { useReviewSla } from './useReviewSla'

describe('pasivo y SLA', () => {
  beforeEach(() => {
    get.mockReset()
  })

  it('carga el pasivo del rango', async () => {
    get.mockResolvedValueOnce({ data: { series: [{ currency: 'USDT' }] } })
    const w = useWalletLiability()
    await w.load('2026-01-01', '2026-01-31')
    expect(get).toHaveBeenCalledWith('/admin/wallets/liability', { params: { from: '2026-01-01', to: '2026-01-31' } })
    expect(w.data.value?.series[0].currency).toBe('USDT')
  })

  it('carga el SLA y reporta errores', async () => {
    get.mockResolvedValueOnce({ data: { sla_hours: 24 } })
    const s = useReviewSla()
    await s.load('a', 'b')
    expect(s.sla.value?.sla_hours).toBe(24)
    get.mockRejectedValueOnce(new Error('x'))
    await s.load('a', 'b')
    expect(s.error.value).toBe('No se pudo cargar el SLA de revisiones.')
  })
})
