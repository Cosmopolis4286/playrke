import { describe, expect, it } from 'vitest'
import { pvpPreview } from '../usePvpQueue'

describe('pvpPreview', () => {
  it('5 x 10 jugadores con 10 % de comisión paga 45 al ganador', () => {
    const p = pvpPreview(5, 10, 10, undefined)
    expect(p.pot).toBe(50)
    expect(p.rake).toBe(5)
    expect(p.net).toBe(45)
    expect(p.opponents).toBe(9)
    expect(p.prizes).toEqual([{ rank: 1, amount: 45 }])
  })

  it('reparte el neto según el reparto de la mesa', () => {
    const p = pvpPreview(5, 3, 10, [{ rank: 1, percent: 0.7 }, { rank: 2, percent: 0.3 }])
    expect(p.net).toBe(13.5)
    expect(p.prizes).toEqual([{ rank: 1, amount: 9.45 }, { rank: 2, amount: 4.05 }])
  })
})
