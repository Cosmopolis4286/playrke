import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { ExportsOverview } from '@js/types/growth/growth'

/** Exportaciones: por tipo, por persona y últimas (quién, qué, cuántas filas). */
export function useExportsOverview() {
  const data = ref<ExportsOverview | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)

  async function load(): Promise<void> {
    loading.value = true
    error.value = null
    try {
      data.value = (await backendClient.get<ExportsOverview>('/admin/exports/overview')).data
    } catch {
      error.value = 'No se pudieron cargar las métricas de exportaciones.'
    } finally {
      loading.value = false
    }
  }

  return { data, loading, error, load }
}
