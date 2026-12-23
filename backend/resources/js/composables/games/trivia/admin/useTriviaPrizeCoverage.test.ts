import { describe, expect, it } from 'vitest'
import { prizeCoverage, type PrizeCoverageInput } from './useTriviaPrizeCoverage'

const base: PrizeCoverageInput = {
  prize_model: 'guaranteed',
  prize_type: 'fixed',
  prize_amount: 100,
  sponsor_prize: 0,
  prize_currency_id: '1',
  entry_fee: 5,
  entry_currency_id: '1',
  max_players: 50
}

describe('prizeCoverage', () => {
  it('calcula cuántos jugadores cubren el premio', () => {
    expect(prizeCoverage(base)).toEqual({ prize: 100, breakEvenPlayers: 20, maxPlayers: 50, exceedsCapacity: false })
  })

  it('avisa cuando ni con la sala llena se cubre', () => {
    expect(prizeCoverage({ ...base, max_players: 10 })?.exceedsCapacity).toBe(true)
  })

  it('redondea hacia arriba y no cuenta el aporte del sponsor', () => {
    expect(prizeCoverage({ ...base, prize_amount: 101, sponsor_prize: 500 })?.breakEvenPlayers).toBe(21)
  })

  it('no aplica a salas gratis, a pozo, a premio acumulado ni a monedas distintas', () => {
    expect(prizeCoverage({ ...base, entry_fee: 0 })).toBeNull()
    expect(prizeCoverage({ ...base, prize_model: 'pool' })).toBeNull()
    expect(prizeCoverage({ ...base, prize_type: 'accumulated' })).toBeNull()
    expect(prizeCoverage({ ...base, entry_currency_id: '2' })).toBeNull()
    expect(prizeCoverage({ ...base, prize_amount: 0 })).toBeNull()
  })
})
