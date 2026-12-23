import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { ReviewSla } from '@js/types/growth/growth'

/** SLA de revisiones manuales (KYC, depósitos, retiros) y motivos de rechazo. */
export function useReviewSla() {
  const sla = ref<ReviewSla | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)

  async function load(from: string, to: string): Promise<void> {
    loading.value = true
    error.value = null
    try {
      sla.value = (await backendClient.get<ReviewSla>('/admin/review-sla', { params: { from, to } })).data
    } catch {
      error.value = 'No se pudo cargar el SLA de revisiones.'
    } finally {
      loading.value = false
    }
  }

  return { sla, loading, error, load }
}
