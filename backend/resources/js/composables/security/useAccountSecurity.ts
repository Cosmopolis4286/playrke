import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { SecurityOverview, UserSecurityDetail } from '@js/types/security/account-security'

/** Seguridad de cuentas (administración): resumen del rango y detalle de un usuario. */
export function useAccountSecurity() {
  const overview = ref<SecurityOverview | null>(null)
  const userDetail = ref<UserSecurityDetail | null>(null)
  const loading = ref(false)
  const userLoading = ref(false)
  const error = ref<string | null>(null)
  const userError = ref<string | null>(null)

  async function loadOverview(from: string, to: string): Promise<void> {
    loading.value = true
    error.value = null
    try {
      overview.value = (await backendClient.get<SecurityOverview>('/admin/security/overview', { params: { from, to } })).data
    } catch {
      error.value = 'No se pudo cargar el resumen de seguridad.'
    } finally {
      loading.value = false
    }
  }

  /** Busca por nombre de usuario exacto y trae su historial. */
  async function loadUser(username: string): Promise<void> {
    userLoading.value = true
    userError.value = null
    userDetail.value = null
    try {
      userDetail.value = (await backendClient.get<UserSecurityDetail>('/admin/security/lookup', { params: { username: username.trim() } })).data
    } catch (e) {
      const notFound = (e as { response?: { status?: number } })?.response?.status === 404
      userError.value = notFound ? 'No se encontró ese usuario.' : 'No se pudo cargar el historial del usuario.'
    } finally {
      userLoading.value = false
    }
  }

  return { overview, userDetail, loading, userLoading, error, userError, loadOverview, loadUser }
}
