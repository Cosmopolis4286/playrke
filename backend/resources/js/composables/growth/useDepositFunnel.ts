import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { DepositFunnel } from '@js/types/growth/growth'

/** Embudo de depósitos y tiempo hasta el primer depósito. */
export function useDepositFunnel() {
  const funnel = ref<DepositFunnel | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)

  async function load(from: string, to: string): Promise<void> {
    loading.value = true
    error.value = null
    try {
      funnel.value = (await backendClient.get<DepositFunnel>('/admin/deposits/funnel', { params: { from, to } })).data
    } catch {
      error.value = 'No se pudo cargar el embudo de depósitos.'
    } finally {
      loading.value = false
    }
  }

  return { funnel, loading, error, load }
}
