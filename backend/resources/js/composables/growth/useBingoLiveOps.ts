import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { BingoLiveOps } from '@js/types/growth/growth'

/** Sorteos en vivo: retraso de inicio y capacidad de workers. */
export function useBingoLiveOps() {
  const data = ref<BingoLiveOps | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)

  async function load(): Promise<void> {
    loading.value = true
    error.value = null
    try {
      data.value = (await backendClient.get<BingoLiveOps>('/admin/bingo-live-ops/overview')).data
    } catch {
      error.value = 'No se pudieron cargar las métricas de sorteos en vivo.'
    } finally {
      loading.value = false
    }
  }

  return { data, loading, error, load }
}
