import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { AchievementOutcomes } from '@js/types/growth/growth'

/** Resultados del sistema de logros (rareza, XP repartido, logros que nadie alcanza). */
export function useAchievementOutcomes() {
  const data = ref<AchievementOutcomes | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)

  async function load(from: string, to: string): Promise<void> {
    loading.value = true
    error.value = null
    try {
      data.value = (await backendClient.get<AchievementOutcomes>('/admin/achievements/overview', { params: { from, to } })).data
    } catch {
      error.value = 'No se pudieron cargar las métricas de logros.'
    } finally {
      loading.value = false
    }
  }

  return { data, loading, error, load }
}
