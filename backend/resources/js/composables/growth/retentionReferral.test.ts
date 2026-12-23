import { beforeEach, describe, expect, it, vi } from 'vitest'

const get = vi.fn()
vi.mock('@js/plugins/axios', () => ({ default: { get: (...a: unknown[]) => get(...a) } }))

import { useRetention } from './useRetention'
import { useReferralConversion } from './useReferralConversion'

describe('retención y referidos', () => {
  beforeEach(() => {
    get.mockReset()
  })

  it('carga la retención del rango', async () => {
    get.mockResolvedValueOnce({ data: { totals: { d1: 40, d7: 20, d30: null }, cohorts: [] } })
    const r = useRetention()
    await r.load('2026-01-01', '2026-03-01')
    expect(get).toHaveBeenCalledWith('/admin/retention', { params: { from: '2026-01-01', to: '2026-03-01' } })
    expect(r.data.value?.totals.d1).toBe(40)
  })

  it('reporta error de retención', async () => {
    get.mockRejectedValueOnce(new Error('x'))
    const r = useRetention()
    await r.load('a', 'b')
    expect(r.error.value).toBe('No se pudo cargar la retención.')
  })

  it('carga la conversión de referidos y reporta errores', async () => {
    get.mockResolvedValueOnce({ data: { totals: { referred: 3 }, referrers: [] } })
    const c = useReferralConversion()
    await c.load('a', 'b')
    expect(get).toHaveBeenCalledWith('/admin/referrals/overview', { params: { from: 'a', to: 'b' } })
    expect(c.data.value?.totals.referred).toBe(3)
    get.mockRejectedValueOnce(new Error('x'))
    await c.load('a', 'b')
    expect(c.error.value).toBe('No se pudo cargar la conversión de referidos.')
  })
})
