import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { AccountActivity } from '@js/types/security/account-security'

/** Actividad reciente de la propia cuenta: accesos, cambios de credenciales y términos aceptados. */
export function useAccountActivity() {
  const activity = ref<AccountActivity | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)

  async function load(): Promise<void> {
    loading.value = true
    error.value = null
    try {
      activity.value = (await backendClient.get<AccountActivity>('/profile/security-activity')).data
    } catch {
      error.value = 'No se pudo cargar la actividad de tu cuenta.'
    } finally {
      loading.value = false
    }
  }

  return { activity, loading, error, load }
}
