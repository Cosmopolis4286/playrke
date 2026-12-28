import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { BingoLeague } from '@js/types/growth/growth'

/** Liga semanal de Bingo y racha de días jugando. */
export function useBingoLeague() {
  const data = ref<BingoLeague | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)

  async function load(): Promise<void> {
    loading.value = true
    error.value = null
    try {
      data.value = (await backendClient.get<BingoLeague>('/bingo/league/data')).data
    } catch {
      error.value = 'No se pudo cargar la liga.'
    } finally {
      loading.value = false
    }
  }

  return { data, loading, error, load }
}
