import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { DeliveryOutcomes } from '@js/types/growth/growth'

/** Entregas de correo y push: enviados, fallidos, cola y configuración. */
export function useDeliveryOutcomes() {
  const data = ref<DeliveryOutcomes | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)

  async function load(): Promise<void> {
    loading.value = true
    error.value = null
    try {
      data.value = (await backendClient.get<DeliveryOutcomes>('/admin/delivery/overview')).data
    } catch {
      error.value = 'No se pudieron cargar las métricas de entregas.'
    } finally {
      loading.value = false
    }
  }

  return { data, loading, error, load }
}
