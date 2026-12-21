import { describe, it, expect, vi, beforeEach } from 'vitest'

const useBattleAbility = vi.fn()
vi.mock('./triviaPlayApi', () => ({ triviaPlayApi: { useBattleAbility: (...a: unknown[]) => useBattleAbility(...a) } }))
vi.mock('@js/plugins/echo', () => ({
  getEchoInstance: () => ({ private: () => ({ listen: vi.fn(), stopListening: vi.fn() }) })
}))
vi.mock('vue', async (orig) => ({ ...(await orig<typeof import('vue')>()), onMounted: vi.fn(), onUnmounted: vi.fn() }))

import { useTriviaBattle } from './useTriviaBattle'
import type { BattleAbilityInfo, BattleSnapshot } from '@js/types/trivia'

const shield: BattleAbilityInfo = { key: 'shield', label: 'Escudo', cost: 25, cooldown: 3, requires_target: false, is_attack: false }
const drain: BattleAbilityInfo = { key: 'time_drain', label: 'Reloj', cost: 30, cooldown: 2, requires_target: true, is_attack: true }

const snapshot = (energy = 50): BattleSnapshot => ({
  energy, max_energy: 100, cooldowns: {}, effects: [], abilities: [shield, drain], opponents: [{ id: '2', name: 'Rival' }]
})

describe('useTriviaBattle', () => {
  beforeEach(() => useBattleAbility.mockReset())

  it('no permite usar una habilidad sin energía suficiente', () => {
    const b = useTriviaBattle(snapshot(10), 'g1', '1', () => ({ id: 'q1', index: 1 }))
    expect(b.canUse(shield, true)).toBe(false)
  })

  it('al activar con éxito descuenta energía, inicia el enfriamiento y bloquea otra en la misma pregunta', async () => {
    useBattleAbility.mockResolvedValue({ ok: true, data: { success: true, energy: 25 } })
    const b = useTriviaBattle(snapshot(50), 'g1', '1', () => ({ id: 'q1', index: 1 }))

    expect(b.canUse(shield, true)).toBe(true)
    expect(await b.activate(shield, null)).toBe(true)

    expect(b.energy.value).toBe(25)
    expect(b.cooldownLeft(shield)).toBe(3)
    expect(b.canUse(drain, true)).toBe(false) // una por pregunta
    b.onNewQuestion()
    expect(b.canUse(drain, true)).toBe(false) // energía 25 < 30
  })

  it('muestra el error del servidor y no cambia el estado', async () => {
    useBattleAbility.mockResolvedValue({ ok: false, data: { success: false, message: 'Sin energía' } })
    const b = useTriviaBattle(snapshot(50), 'g1', '1', () => ({ id: 'q1', index: 1 }))

    expect(await b.activate(shield, null)).toBe(false)
    expect(b.energy.value).toBe(50)
    expect(b.message.value).toEqual({ tone: 'danger', text: 'Sin energía' })
  })

  it('queda inactivo sin estado de batalla (sala clásica)', () => {
    const b = useTriviaBattle(null, 'g1', '1', () => null)
    expect(b.enabled.value).toBe(false)
    expect(b.canUse(shield, true)).toBe(false)
  })
})
