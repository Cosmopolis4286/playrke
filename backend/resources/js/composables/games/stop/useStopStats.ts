import { ref } from 'vue'
import { stopApi } from '@js/composables/games/stop/stopApi'
import type { StopLeaderboardEntry, StopMyStats } from '@js/types/stop'

/** Estadísticas propias y ranking de Stop. Un fallo de red deja `failed` en true sin lanzar. */
export function useStopStats() {
  const me = ref<StopMyStats | null>(null)
  const board = ref<StopLeaderboardEntry[]>([])
  const meId = ref('')
  const minGames = ref(0)
  const loading = ref(false)
  const failed = ref(false)

  async function load(): Promise<void> {
    loading.value = true
    const res = await stopApi.stats()
    loading.value = false
    if (res.ok && res.data.me) {
      me.value = res.data.me
      board.value = res.data.leaderboard ?? []
      meId.value = res.data.me_id ?? ''
      minGames.value = res.data.min_games ?? 0
      failed.value = false
    } else {
      failed.value = true
    }
  }

  return { me, board, meId, minGames, loading, failed, load }
}
