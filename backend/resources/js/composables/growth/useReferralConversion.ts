import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { ReferralOverview } from '@js/types/growth/growth'

/** Conversión de referidos: verificados, depositantes y XP, por referente. */
export function useReferralConversion() {
  const data = ref<ReferralOverview | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)

  async function load(from: string, to: string): Promise<void> {
    loading.value = true
    error.value = null
    try {
      data.value = (await backendClient.get<ReferralOverview>('/admin/referrals/overview', { params: { from, to } })).data
    } catch {
      error.value = 'No se pudo cargar la conversión de referidos.'
    } finally {
      loading.value = false
    }
  }

  return { data, loading, error, load }
}
