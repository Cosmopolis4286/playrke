import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { WalletLiability } from '@js/types/growth/growth'

/** Pasivo de billeteras: saldo de jugadores por moneda y por día. */
export function useWalletLiability() {
  const data = ref<WalletLiability | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)

  async function load(from: string, to: string): Promise<void> {
    loading.value = true
    error.value = null
    try {
      data.value = (await backendClient.get<WalletLiability>('/admin/wallets/liability', { params: { from, to } })).data
    } catch {
      error.value = 'No se pudo cargar el pasivo de billeteras.'
    } finally {
      loading.value = false
    }
  }

  return { data, loading, error, load }
}
