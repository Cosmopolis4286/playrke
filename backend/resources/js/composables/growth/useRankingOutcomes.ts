import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { RankingOutcomes } from '@js/types/growth/growth'

/** Rankings: tamaño de cada uno, distribución de habilidad y estado de la caché. */
export function useRankingOutcomes() {
  const data = ref<RankingOutcomes | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)

  async function load(): Promise<void> {
    loading.value = true
    error.value = null
    try {
      data.value = (await backendClient.get<RankingOutcomes>('/admin/rankings/overview')).data
    } catch {
      error.value = 'No se pudieron cargar las métricas de rankings.'
    } finally {
      loading.value = false
    }
  }

  return { data, loading, error, load }
}
