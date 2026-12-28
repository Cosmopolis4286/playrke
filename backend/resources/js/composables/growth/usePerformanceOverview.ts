import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { PerformanceOverview } from '@js/types/growth/growth'

/** Caché y rendimiento: aciertos de caché, reservas servidas, fallos externos y memoria de Redis. */
export function usePerformanceOverview() {
  const data = ref<PerformanceOverview | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)

  async function load(): Promise<void> {
    loading.value = true
    error.value = null
    try {
      data.value = (await backendClient.get<PerformanceOverview>('/admin/performance/overview')).data
    } catch {
      error.value = 'No se pudieron cargar las métricas de rendimiento.'
    } finally {
      loading.value = false
    }
  }

  return { data, loading, error, load }
}
