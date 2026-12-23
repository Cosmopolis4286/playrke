import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { AntiCheatOutcomes, MarketplaceOutcomes } from '@js/types/growth/growth'

/**
 * Resultados del marketplace y del anti-trampa. Cada bloque se carga por separado porque
 * requieren permisos distintos: un 403 en uno no debe ocultar el otro.
 */
export function useOutcomes() {
  const marketplace = ref<MarketplaceOutcomes | null>(null)
  const antiCheat = ref<AntiCheatOutcomes | null>(null)
  const loading = ref(false)
  const marketplaceError = ref<string | null>(null)
  const antiCheatError = ref<string | null>(null)

  const denied = (e: unknown): boolean => (e as { response?: { status?: number } })?.response?.status === 403

  async function load(from: string, to: string): Promise<void> {
    loading.value = true
    marketplaceError.value = null
    antiCheatError.value = null
    const params = { from, to }
    await Promise.all([
      backendClient.get<MarketplaceOutcomes>('/admin/marketplace/outcomes', { params })
        .then(r => { marketplace.value = r.data })
        .catch(e => { marketplace.value = null; marketplaceError.value = denied(e) ? null : 'No se pudo cargar el marketplace.' }),
      backendClient.get<AntiCheatOutcomes>('/admin/anticheat/outcomes', { params })
        .then(r => { antiCheat.value = r.data })
        .catch(e => { antiCheat.value = null; antiCheatError.value = denied(e) ? null : 'No se pudo cargar el anti-trampa.' })
    ])
    loading.value = false
  }

  return { marketplace, antiCheat, loading, marketplaceError, antiCheatError, load }
}
