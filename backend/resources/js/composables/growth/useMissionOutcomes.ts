import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { MissionOutcomes } from '@js/types/growth/growth'

/** Resultados de las misiones diarias (completadas, tasa y XP repartido). */
export function useMissionOutcomes() {
  const data = ref<MissionOutcomes | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)

  async function load(from: string, to: string): Promise<void> {
    loading.value = true
    error.value = null
    try {
      data.value = (await backendClient.get<MissionOutcomes>('/admin/missions/overview', { params: { from, to } })).data
    } catch {
      error.value = 'No se pudieron cargar las métricas de misiones.'
    } finally {
      loading.value = false
    }
  }

  return { data, loading, error, load }
}
