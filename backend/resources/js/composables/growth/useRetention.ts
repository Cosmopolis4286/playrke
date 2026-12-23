import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { RetentionOverview } from '@js/types/growth/growth'

/** Retención por cohorte semanal (D1, D7, D30) y actividad diaria. */
export function useRetention() {
  const data = ref<RetentionOverview | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)

  async function load(from: string, to: string): Promise<void> {
    loading.value = true
    error.value = null
    try {
      data.value = (await backendClient.get<RetentionOverview>('/admin/retention', { params: { from, to } })).data
    } catch {
      error.value = 'No se pudo cargar la retención.'
    } finally {
      loading.value = false
    }
  }

  return { data, loading, error, load }
}
