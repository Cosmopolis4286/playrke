import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { EmailPreference } from '@js/types/notifications/push'

/** Activar o desactivar los avisos opcionales por correo (verificación y recuperación se envían siempre). */
export function useEmailPreference() {
  const pref = ref<EmailPreference | null>(null)
  const busy = ref(false)
  const error = ref<string | null>(null)

  async function load(): Promise<void> {
    try {
      pref.value = (await backendClient.get<EmailPreference>('/email-notifications')).data
    } catch {
      error.value = 'No se pudo cargar la preferencia de correo.'
    }
  }

  async function setEnabled(enabled: boolean): Promise<void> {
    busy.value = true
    error.value = null
    try {
      pref.value = (await backendClient.put<EmailPreference>('/email-notifications', { enabled })).data
    } catch {
      error.value = 'No se pudo guardar la preferencia.'
    } finally {
      busy.value = false
    }
  }

  return { pref, busy, error, load, setEnabled }
}
