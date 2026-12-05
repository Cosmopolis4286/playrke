import { describe, expect, it } from 'vitest'
import {
  categoryIcon, feeLabel, fillPercent, fillTone, groupByCategory, hasFee, hasPrize, prizeLabel, UNCATEGORIZED,
  type LobbyRoom
} from './triviaLobby'

const room = (over: Partial<LobbyRoom> = {}): LobbyRoom => ({
  id: '1', code: 'ABC123', title: 'Sala', description: null, category: null, status: 'waiting',
  game_mode: 'free_for_all', max_players: 10, current_players: 0, question_count: 5, time_per_question: 20,
  created_at: '', entry_fee: 0, entry_currency_symbol: null, prize_amount: 0, prize_type: null,
  prize_currency_symbol: null, ...over
})

describe('fillPercent / fillTone', () => {
  it('calcula la ocupación y la acota a 100', () => {
    expect(fillPercent(room({ current_players: 3, max_players: 10 }))).toBe(30)
    expect(fillPercent(room({ current_players: 12, max_players: 10 }))).toBe(100)
    expect(fillPercent(room({ current_players: 3, max_players: 0 }))).toBe(0)
  })

  it('marca la urgencia por umbrales', () => {
    expect([0, 59, 60, 89, 90].map(fillTone)).toEqual(['low', 'low', 'medium', 'medium', 'high'])
  })
})

describe('feeLabel / prizeLabel', () => {
  it('muestra "Gratis" sin entrada', () => {
    expect(hasFee(room())).toBe(false)
    expect(feeLabel(room())).toBe('Gratis')
  })

  it('formatea montos enteros y decimales con su símbolo', () => {
    expect(feeLabel(room({ entry_fee: '10', entry_currency_symbol: '$' }))).toBe('$ 10')
    expect(feeLabel(room({ entry_fee: 2.5, entry_currency_symbol: 'Bs' }))).toBe('Bs 2.50')
    expect(prizeLabel(room({ prize_amount: 50, prize_currency_symbol: '$' }))).toBe('$ 50')
  })

  it('distingue bote acumulado de sala sin premio', () => {
    expect(hasPrize(room())).toBe(false)
    expect(prizeLabel(room({ prize_type: 'accumulated' }))).toBe('Acumulado')
    expect(prizeLabel(room())).toBe('—')
  })
})

describe('categoryIcon', () => {
  it('usa un ícono por categoría, uno genérico y otro sin categoría', () => {
    expect(categoryIcon('Geografía')).toBe('🌍')
    expect(categoryIcon('Inventada')).toBe('🏷️')
    expect(categoryIcon(null)).toBe('🎯')
  })
})

describe('groupByCategory', () => {
  it('agrupa conservando el orden y reúne las salas sin categoría', () => {
    const groups = groupByCategory([
      room({ id: 'a', category: 'Arte' }),
      room({ id: 'b', category: null }),
      room({ id: 'c', category: 'Arte' })
    ])

    expect(groups.map((g) => g.name)).toEqual(['Arte', UNCATEGORIZED])
    expect(groups[0].rooms.map((r) => r.id)).toEqual(['a', 'c'])
  })

  it('devuelve vacío sin salas', () => {
    expect(groupByCategory([])).toEqual([])
  })
})
