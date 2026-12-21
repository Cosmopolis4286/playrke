import { describe, expect, it, vi, beforeEach } from 'vitest'

const get = vi.fn()
const put = vi.fn()
const post = vi.fn()
vi.mock('@js/plugins/axios', () => ({ default: { get: (...a: unknown[]) => get(...a), put: (...a: unknown[]) => put(...a), post: (...a: unknown[]) => post(...a) } }))

import { useResponsibleGaming } from './useResponsibleGaming'

const base = {
  limits: { daily: 25, weekly: null, monthly: null },
  spent: { daily: 20, weekly: 20, monthly: 20 },
  pending: null,
  pending_effective_at: null,
  self_excluded_until: null,
  cooldown_hours: 24,
  exclusion_days: [1, 7, 30]
}

describe('useResponsibleGaming', () => {
  beforeEach(() => {
    get.mockReset()
    put.mockReset()
    post.mockReset()
  })

  it('carga el estado del jugador', async () => {
    get.mockResolvedValue({ data: base })
    const rg = useResponsibleGaming()
    await rg.load()
    expect(get).toHaveBeenCalledWith('/bingo/responsible-gaming/data')
    expect(rg.state.value?.limits.daily).toBe(25)
  })

  it('avisa del enfriamiento cuando el cambio queda pendiente', async () => {
    put.mockResolvedValue({ data: { ...base, pending: { daily: 100 } } })
    const rg = useResponsibleGaming()
    await rg.setLimit('daily', 100)
    expect(put).toHaveBeenCalledWith('/bingo/responsible-gaming/limits', { daily: 100 })
    expect(rg.message.value).toContain('24 h')
  })

  it('un límite más bajo se confirma sin espera', async () => {
    put.mockResolvedValue({ data: { ...base, limits: { daily: 10, weekly: null, monthly: null } } })
    const rg = useResponsibleGaming()
    await rg.setLimit('daily', 10)
    expect(rg.message.value).toBe('Límite guardado.')
  })

  it('muestra el error del servidor al autoexcluirse', async () => {
    post.mockRejectedValue({ response: { data: { message: 'Días no válidos' } } })
    const rg = useResponsibleGaming()
    await rg.selfExclude(5)
    expect(rg.error.value).toBe('Días no válidos')
  })
})
