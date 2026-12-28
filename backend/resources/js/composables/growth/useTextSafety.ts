import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { TextSafetyOverview } from '@js/types/growth/growth'

/** Texto libre: usernames fuera de formato, peticiones normalizadas por día y límites en uso. */
export function useTextSafety() {
  const data = ref<TextSafetyOverview | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)

  async function load(): Promise<void> {
    loading.value = true
    error.value = null
    try {
      data.value = (await backendClient.get<TextSafetyOverview>('/admin/text-safety/overview')).data
    } catch {
      error.value = 'No se pudieron cargar las métricas de texto libre.'
    } finally {
      loading.value = false
    }
  }

  return { data, loading, error, load }
}
