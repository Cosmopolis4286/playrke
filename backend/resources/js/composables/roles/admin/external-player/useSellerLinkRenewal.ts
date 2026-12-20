import { ref } from 'vue'
import axios from 'axios'

export interface LinkRenewalSeller {
  user_id: string
  name: string
  email: string | null
  /** Tiene el permiso (por delegación directa o heredado del rol). */
  enabled: boolean
  /** Heredado del rol: no se revoca desde este panel. */
  via_role: boolean
  expires_at: string | null
}

const BASE = '/admin/external-players/link-renewal/sellers'

/**
 * Delegación a vendedores del permiso de regenerar los enlaces de sus
 * compradores externos. El backend limita el listado y las acciones al árbol
 * de quien opera (admin: todos; comercio/agencia: solo sus vendedores).
 */
export function useSellerLinkRenewal() {
  const sellers = ref<LinkRenewalSeller[]>([])
  const loading = ref(false)
  const savingId = ref<string | null>(null)

  async function load(search = '') {
    loading.value = true
    try {
      const { data } = await axios.get<{ sellers: LinkRenewalSeller[] }>(BASE, { params: { search: search || undefined } })
      sellers.value = data.sellers
    } finally {
      loading.value = false
    }
  }

  /** `days`: vigencia de la delegación; null = sin vencimiento. */
  async function setEnabled(seller: LinkRenewalSeller, enabled: boolean, days: number | null = null) {
    savingId.value = seller.user_id
    try {
      const expiresAt = enabled && days ? new Date(Date.now() + days * 86_400_000).toISOString() : null
      await axios.put(`${BASE}/${seller.user_id}`, { enabled, expires_at: expiresAt })
      await load()
    } finally {
      savingId.value = null
    }
  }

  return { sellers, loading, savingId, load, setEnabled }
}
