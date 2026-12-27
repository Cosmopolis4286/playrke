import { ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { NotificationItem, NotificationPage, NotificationPreferences } from '@js/types/notifications'

/** Centro de notificaciones: lista paginada con filtros, marcar/borrar y preferencias por tipo. */
export function useNotificationCenter(initialMuted: string[]) {
  const items = ref<NotificationItem[]>([])
  const page = ref(1)
  const hasMore = ref(false)
  const unreadCount = ref(0)
  const loading = ref(false)
  const error = ref<string | null>(null)
  const filters = ref<{ type: string; unread: boolean }>({ type: '', unread: false })
  const muted = ref<string[]>([...initialMuted])

  async function load(reset = true): Promise<void> {
    if (reset) {
      page.value = 1
    }
    loading.value = true
    error.value = null
    try {
      const params: Record<string, string | number> = { page: page.value }
      if (filters.value.type) params.type = filters.value.type
      if (filters.value.unread) params.is_read = 0
      const { data } = await backendClient.get<NotificationPage>('/notifications', { params })
      items.value = reset ? data.data : [...items.value, ...data.data]
      hasMore.value = data.has_more
      unreadCount.value = data.unread_count
    } catch {
      error.value = 'No se pudieron cargar las notificaciones.'
    } finally {
      loading.value = false
    }
  }

  async function loadMore(): Promise<void> {
    page.value += 1
    await load(false)
  }

  async function markRead(item: NotificationItem): Promise<void> {
    if (item.is_read) return
    await backendClient.post(`/notifications/${item.id}/mark-read`)
    item.is_read = true
    unreadCount.value = Math.max(0, unreadCount.value - 1)
  }

  async function markAllRead(): Promise<void> {
    await backendClient.post('/notifications/mark-all-read')
    items.value.forEach((n) => { n.is_read = true })
    unreadCount.value = 0
  }

  async function remove(item: NotificationItem): Promise<void> {
    await backendClient.delete(`/notifications/${item.id}`)
    items.value = items.value.filter((n) => n.id !== item.id)
    if (!item.is_read) unreadCount.value = Math.max(0, unreadCount.value - 1)
  }

  async function toggleMuted(type: string): Promise<void> {
    const next = muted.value.includes(type) ? muted.value.filter((t) => t !== type) : [...muted.value, type]
    const { data } = await backendClient.put<Pick<NotificationPreferences, 'muted_types'>>('/notifications/preferences', { muted_types: next })
    muted.value = data.muted_types
  }

  return { items, hasMore, unreadCount, loading, error, filters, muted, load, loadMore, markRead, markAllRead, remove, toggleMuted }
}
