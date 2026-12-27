import { beforeEach, describe, expect, it, vi } from 'vitest'

const stats = vi.fn()
vi.mock('@js/composables/games/stop/stopApi', () => ({ stopApi: { stats: () => stats() } }))

import { useStopStats } from './useStopStats'

const me = { games_played: 4, games_won: 2, win_rate: 0.5, total_points: 700, best_game_score: 300, answers_total: 20, answers_valid: 15, valid_rate: 0.75, stops_pressed: 1, rank: 3 }

describe('useStopStats', () => {
  beforeEach(() => stats.mockReset())

  it('carga mis estadísticas, el ranking y el mínimo de partidas', async () => {
    stats.mockResolvedValue({ ok: true, status: 200, data: { success: true, me, leaderboard: [{ rank: 1, user_id: '9', name: 'ana', games_played: 5, games_won: 4, total_points: 900 }], me_id: '7', min_games: 3 } })
    const s = useStopStats()

    await s.load()

    expect(s.me.value?.rank).toBe(3)
    expect(s.board.value).toHaveLength(1)
    expect(s.meId.value).toBe('7')
    expect(s.minGames.value).toBe(3)
    expect(s.failed.value).toBe(false)
    expect(s.loading.value).toBe(false)
  })

  it('un fallo de red marca failed sin lanzar y conserva lo ya cargado', async () => {
    stats.mockResolvedValueOnce({ ok: true, status: 200, data: { success: true, me, leaderboard: [], me_id: '7', min_games: 3 } })
    const s = useStopStats()
    await s.load()

    stats.mockResolvedValueOnce({ ok: false, status: 0, data: { success: false } })
    await s.load()

    expect(s.failed.value).toBe(true)
    expect(s.me.value?.games_played).toBe(4)
  })
})
