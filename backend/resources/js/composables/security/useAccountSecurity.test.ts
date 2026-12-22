import { beforeEach, describe, expect, it, vi } from 'vitest'

const get = vi.fn()
vi.mock('@js/plugins/axios', () => ({ default: { get: (...a: unknown[]) => get(...a) } }))

import { useAccountSecurity } from './useAccountSecurity'
import { useAccountActivity } from './useAccountActivity'

describe('seguridad de cuentas', () => {
  beforeEach(() => {
    get.mockReset()
  })

  it('carga el resumen del rango', async () => {
    get.mockResolvedValue({ data: { logins: { ok: 1, failed: 0 } } })
    const s = useAccountSecurity()
    await s.loadOverview('2026-01-01', '2026-01-31')
    expect(get).toHaveBeenCalledWith('/admin/security/overview', { params: { from: '2026-01-01', to: '2026-01-31' } })
    expect(s.overview.value?.logins.ok).toBe(1)
  })

  it('busca al usuario por nombre y avisa si no existe', async () => {
    get.mockRejectedValue({ response: { status: 404 } })
    const s = useAccountSecurity()
    await s.loadUser('  nadie ')
    expect(get).toHaveBeenCalledWith('/admin/security/lookup', { params: { username: 'nadie' } })
    expect(s.userError.value).toBe('No se encontró ese usuario.')
    expect(s.userDetail.value).toBeNull()
  })

  it('carga la actividad propia y reporta fallos', async () => {
    get.mockResolvedValueOnce({ data: { events: [], consents: [] } })
    const a = useAccountActivity()
    await a.load()
    expect(get).toHaveBeenCalledWith('/profile/security-activity')
    expect(a.activity.value?.events).toEqual([])

    get.mockRejectedValueOnce(new Error('x'))
    await a.load()
    expect(a.error.value).toBe('No se pudo cargar la actividad de tu cuenta.')
  })
})
