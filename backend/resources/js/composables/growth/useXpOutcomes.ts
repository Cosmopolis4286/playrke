import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { XpHistory, XpOutcomes } from '@js/types/growth/growth'

/** Niveles y XP: distribución, XP repartido por origen y día, e historial de un jugador. */
export function useXpOutcomes() {
  const data = ref<XpOutcomes | null>(null)
  const history = ref<XpHistory | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)
  const historyError = ref<string | null>(null)

  async function load(from: string, to: string): Promise<void> {
    loading.value = true
    error.value = null
    try {
      data.value = (await backendClient.get<XpOutcomes>('/admin/xp/overview', { params: { from, to } })).data
    } catch {
      error.value = 'No se pudieron cargar las métricas de XP.'
    } finally {
      loading.value = false
    }
  }

  async function loadHistory(username: string): Promise<void> {
    historyError.value = null
    history.value = null
    try {
      history.value = (await backendClient.get<XpHistory>('/admin/xp/history', { params: { username } })).data
    } catch {
      historyError.value = 'Jugador no encontrado o sin acceso.'
    }
  }

  return { data, history, loading, error, historyError, load, loadHistory }
}
