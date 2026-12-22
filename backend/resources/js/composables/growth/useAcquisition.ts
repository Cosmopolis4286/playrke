import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { AcquisitionCostRow, AcquisitionOverview, NewAcquisitionCost } from '@js/types/growth/growth'

/** Adquisición: resumen por canal/campaña/dispositivo/país y carga del gasto de marketing. */
export function useAcquisition() {
  const overview = ref<AcquisitionOverview | null>(null)
  const costs = ref<AcquisitionCostRow[]>([])
  const loading = ref(false)
  const error = ref<string | null>(null)

  async function load(from: string, to: string): Promise<void> {
    loading.value = true
    error.value = null
    try {
      const params = { from, to }
      const [o, c] = await Promise.all([
        backendClient.get<AcquisitionOverview>('/admin/acquisition/overview', { params }),
        backendClient.get<{ data: AcquisitionCostRow[] }>('/admin/acquisition/costs', { params })
      ])
      overview.value = o.data
      costs.value = c.data.data
    } catch {
      error.value = 'No se pudo cargar la adquisición.'
    } finally {
      loading.value = false
    }
  }

  async function addCost(cost: NewAcquisitionCost): Promise<boolean> {
    try {
      await backendClient.post('/admin/acquisition/costs', cost)

      return true
    } catch {
      error.value = 'No se pudo guardar el gasto.'

      return false
    }
  }

  async function removeCost(id: string): Promise<boolean> {
    try {
      await backendClient.delete(`/admin/acquisition/costs/${id}`)

      return true
    } catch {
      error.value = 'No se pudo eliminar el gasto.'

      return false
    }
  }

  return { overview, costs, loading, error, load, addCost, removeCost }
}
