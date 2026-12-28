import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { SearchOverview } from '@js/types/growth/growth'

/** Búsqueda y filtros: búsquedas lentas, bloqueos por frecuencia y topes aplicados. */
export function useSearchOverview() {
  const data = ref<SearchOverview | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)

  async function load(): Promise<void> {
    loading.value = true
    error.value = null
    try {
      data.value = (await backendClient.get<SearchOverview>('/admin/search/overview')).data
    } catch {
      error.value = 'No se pudieron cargar las métricas de búsqueda.'
    } finally {
      loading.value = false
    }
  }

  return { data, loading, error, load }
}
