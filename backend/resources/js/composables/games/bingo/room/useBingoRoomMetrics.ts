import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type {
  PurchaseAttemptsSummary,
  RoomCardsMetrics,
  RoomFunnelMetrics,
  RoomPlayersMetrics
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

  async function load(force = false): Promise<void> {
    if (loading.value || (loaded.value && !force)) return

    loading.value = true
    error.value = null
    try {
      const key = roomKey()
      const [c, p, a, f] = await Promise.all([
        backendClient.get<RoomCardsMetrics>(`/bingo-rooms/${key}/cards/custom-stats`),
        backendClient.get<RoomPlayersMetrics>(`/bingo-rooms/${key}/players/metrics`),
        backendClient.get<PurchaseAttemptsSummary>(`/bingo-rooms/${key}/purchase-attempts`),
        backendClient.get<RoomFunnelMetrics>(`/bingo-rooms/${key}/funnel`)
      ])
      cards.value = c.data
      players.value = p.data
      attempts.value = a.data
      funnel.value = f.data
      loaded.value = true
    } catch {
      error.value = 'No se pudieron cargar las métricas de la sala.'
    } finally {
      loading.value = false
    }
  }

  return { loading, error, loaded, cards, players, attempts, funnel, load }
}
