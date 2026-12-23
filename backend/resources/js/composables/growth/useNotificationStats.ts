import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { NotificationOverview } from '@js/types/growth/growth'

/** Entrega de notificaciones: enviadas, leídas y tiempo hasta la lectura, por tipo. */
export function useNotificationStats() {
  const data = ref<NotificationOverview | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)

  async function load(from: string, to: string): Promise<void> {
    loading.value = true
    error.value = null
    try {
      data.value = (await backendClient.get<NotificationOverview>('/admin/notifications/stats', { params: { from, to } })).data
    } catch {
      error.value = 'No se pudieron cargar las notificaciones.'
    } finally {
      loading.value = false
    }
  }

  return { data, loading, error, load }
}
