import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type {
  ConfigChangesSummary,  NearWinsSummary,
  PayoutsSummary,
  PurchaseAttemptsSummary,
  RoomCardsMetrics,
  RoomFunnelMetrics,
  RoomPlayersMetrics,
  RoomStatsSnapshot
} from '@js/types/games/bingo/report/player-metrics'

/**
 * Métricas de venta de una sala: cartones y recargos, LTV de jugadores y
 * compras rechazadas. Se cargan bajo demanda (al abrir la pestaña).
 */
export function useBingoRoomMetrics(roomKey: () => string | number) {
  const loading = ref(false)
  const error = ref<string | null>(null)
  const loaded = ref(false)
  const cards = ref<RoomCardsMetrics | null>(null)
  const players = ref<RoomPlayersMetrics | null>(null)
  const attempts = ref<PurchaseAttemptsSummary | null>(null)
  const funnel = ref<RoomFunnelMetrics | null>(null)
  /** Snapshot final: null mientras la sala no se cierra (el endpoint responde 404). */
  const stats = ref<RoomStatsSnapshot | null>(null)
  const nearWins = ref<NearWinsSummary | null>(null)
  const payouts = ref<PayoutsSummary | null>(null)
  const configChanges = ref<ConfigChangesSummary | null>(null)

  async function load(force = false): Promise<void> {
    if (loading.value || (loaded.value && !force)) return

    loading.value = true
    error.value = null
    try {
      const key = roomKey()
      const [c, p, a, f, st, nw, po, cc] = await Promise.all([
        backendClient.get<RoomCardsMetrics>(`/bingo-rooms/${key}/cards/custom-stats`),
        backendClient.get<RoomPlayersMetrics>(`/bingo-rooms/${key}/players/metrics`),
        backendClient.get<PurchaseAttemptsSummary>(`/bingo-rooms/${key}/purchase-attempts`),
        backendClient.get<RoomFunnelMetrics>(`/bingo-rooms/${key}/funnel`),
        backendClient.get<RoomStatsSnapshot>(`/bingo-rooms/${key}/stats`).catch(() => null),
        backendClient.get<NearWinsSummary>(`/bingo-rooms/${key}/near-wins`),
        backendClient.get<PayoutsSummary>(`/bingo-rooms/${key}/prize-payouts`),
        backendClient.get<ConfigChangesSummary>(`/bingo-rooms/${key}/config-changes`)
      ])
      cards.value = c.data
      players.value = p.data
      attempts.value = a.data
      funnel.value = f.data
      stats.value = st?.data ?? null
      nearWins.value = nw.data
      payouts.value = po.data
      configChanges.value = cc.data
      loaded.value = true
    } catch {
      error.value = 'No se pudieron cargar las métricas de la sala.'
    } finally {
      loading.value = false
    }
  }

  return { loading, error, loaded, cards, players, attempts, funnel, stats, nearWins, payouts, configChanges, load }
}
