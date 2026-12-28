import { computed, ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { PushStatus } from '@js/types/notifications/push'

/** La clave pública VAPID llega en base64url; el navegador la pide como bytes. */
export function urlBase64ToUint8Array(base64: string): Uint8Array {
  const padded = base64 + '='.repeat((4 - (base64.length % 4)) % 4)
  const raw = atob(padded.replace(/-/g, '+').replace(/_/g, '/'))
  return Uint8Array.from(raw, (c) => c.charCodeAt(0))
}

/** Activar o desactivar las notificaciones push de este navegador. */
export function usePushNotifications() {
  const status = ref<PushStatus | null>(null)
  const subscribed = ref(false)
  const denied = ref(false)
  const busy = ref(false)
  const error = ref<string | null>(null)

  const supported = typeof window !== 'undefined'
    && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window
  const available = computed(() => supported && !!status.value?.available)

  async function currentSubscription(): Promise<PushSubscription | null> {
    const reg = await navigator.serviceWorker.getRegistration('/sw.js')
    return reg ? reg.pushManager.getSubscription() : null
  }

  async function load(): Promise<void> {
    if (!supported) return
    try {
      status.value = (await backendClient.get<PushStatus>('/push')).data
      denied.value = Notification.permission === 'denied'
      subscribed.value = !!(await currentSubscription())
    } catch {
      error.value = 'No se pudo cargar el estado de las notificaciones push.'
    }
  }

  async function enable(): Promise<void> {
    if (!status.value?.public_key) return
    busy.value = true
    error.value = null
    try {
      const permission = await Notification.requestPermission()
      if (permission !== 'granted') {
        denied.value = permission === 'denied'
        error.value = 'Debes permitir las notificaciones en el navegador.'
        return
      }
      const reg = await navigator.serviceWorker.register('/sw.js')
      await navigator.serviceWorker.ready
      const sub = (await reg.pushManager.getSubscription())
        ?? await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: urlBase64ToUint8Array(status.value.public_key) as unknown as ArrayBuffer })
      const json = sub.toJSON()
      await backendClient.post('/push', { endpoint: json.endpoint, keys: json.keys })
      subscribed.value = true
    } catch {
      error.value = 'No se pudieron activar las notificaciones push.'
    } finally {
      busy.value = false
    }
  }

  async function disable(): Promise<void> {
    busy.value = true
    error.value = null
    try {
      const sub = await currentSubscription()
      if (sub) {
        await backendClient.delete('/push', { data: { endpoint: sub.endpoint } })
        await sub.unsubscribe()
      }
      subscribed.value = false
    } catch {
      error.value = 'No se pudieron desactivar las notificaciones push.'
    } finally {
      busy.value = false
    }
  }

  return { status, available, subscribed, denied, busy, error, load, enable, disable }
}
