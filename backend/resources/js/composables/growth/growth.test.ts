import { beforeEach, describe, expect, it, vi } from 'vitest'

const get = vi.fn()
const post = vi.fn()
const del = vi.fn()
vi.mock('@js/plugins/axios', () => ({
  default: {
    get: (...a: unknown[]) => get(...a),
    post: (...a: unknown[]) => post(...a),
    delete: (...a: unknown[]) => del(...a)
  }
}))

import { useAcquisition } from './useAcquisition'
import { useDepositFunnel } from './useDepositFunnel'
import { captureAttribution, getAttribution } from '@js/utils/signupAttribution'

describe('crecimiento', () => {
  beforeEach(() => {
    get.mockReset()
    post.mockReset()
    del.mockReset()
    sessionStorage.clear()
  })

  it('carga adquisición y gasto del rango', async () => {
    get.mockResolvedValueOnce({ data: { totals: { registrations: 3 } } }).mockResolvedValueOnce({ data: { data: [{ id: '1' }] } })
    const a = useAcquisition()
    await a.load('2026-01-01', '2026-01-31')
    expect(get).toHaveBeenCalledWith('/admin/acquisition/overview', { params: { from: '2026-01-01', to: '2026-01-31' } })
    expect(a.overview.value?.totals.registrations).toBe(3)
    expect(a.costs.value).toHaveLength(1)
  })

  it('guarda y elimina gastos, avisando si falla', async () => {
    post.mockResolvedValueOnce({ data: {} })
    const a = useAcquisition()
    expect(await a.addCost({ source: 'facebook', spent_on: '2026-01-01', amount_usd: 10 })).toBe(true)
    del.mockRejectedValueOnce(new Error('x'))
    expect(await a.removeCost('9')).toBe(false)
    expect(a.error.value).toBe('No se pudo eliminar el gasto.')
  })

  it('carga el embudo y reporta el error', async () => {
    get.mockResolvedValueOnce({ data: { first_deposit: { deposited: 1 } } })
    const f = useDepositFunnel()
    await f.load('a', 'b')
    expect(f.funnel.value?.first_deposit.deposited).toBe(1)
    get.mockRejectedValueOnce(new Error('x'))
    await f.load('a', 'b')
    expect(f.error.value).toBe('No se pudo cargar el embudo de depósitos.')
  })

  it('captura utm y referrer la primera vez y no los pisa', () => {
    captureAttribution('?utm_source=Facebook&utm_campaign=promo', 'https://www.google.com/search?q=x')
    expect(getAttribution()).toEqual({ source: 'Facebook', campaign: 'promo', referrer: 'www.google.com' })
    captureAttribution('?utm_source=otro', '')
    expect(getAttribution()?.source).toBe('Facebook')
  })
})
