import { onBeforeUnmount, ref } from 'vue'
import backendClient from '@js/plugins/axios'
import type { TelegramLinkCode, TelegramStatus } from '@js/types/notifications/telegram'

const POLL_MS = 4000

/** Conectar, pausar y desconectar el Telegram del usuario para recibir avisos por el bot. */
export function useTelegramLink() {
  const status = ref<TelegramStatus | null>(null)
  const deepLink = ref<string | null>(null)
  const busy = ref(false)
  const error = ref<string | null>(null)
  let timer: ReturnType<typeof setInterval> | null = null
  let stopAt = 0

  function stopPolling(): void {
    if (timer) clearInterval(timer)
    timer = null
  }

  async function load(): Promise<void> {
    try {
      status.value = (await backendClient.get<TelegramStatus>('/telegram')).data
    } catch {
      error.value = 'No se pudo cargar el estado de Telegram.'
    }
  }

  /** Mientras el usuario completa el paso en Telegram, consulta hasta que quede vinculado o venza el código. */
  function pollUntilLinked(expiresInSeconds: number): void {
    stopPolling()
    stopAt = Date.now() + expiresInSeconds * 1000
    timer = setInterval(async () => {
      await load()
      if (status.value?.linked || Date.now() > stopAt) {
        stopPolling()
        if (status.value?.linked) deepLink.value = null
      }
    }, POLL_MS)
  }

  async function connect(): Promise<void> {
    busy.value = true
    error.value = null
    try {
      const { data } = await backendClient.post<TelegramLinkCode>('/telegram/link')
      deepLink.value = data.deep_link
      pollUntilLinked(data.expires_in)
    } catch {
      error.value = 'Telegram no está disponible por ahora.'
    } finally {
      busy.value = false
    }
  }

  async function setEnabled(enabled: boolean): Promise<void> {
    busy.value = true
    error.value = null
    try {
      status.value = (await backendClient.put<TelegramStatus>('/telegram', { enabled })).data
    } catch {
      error.value = 'No se pudo guardar el cambio.'
    } finally {
      busy.value = false
    }
  }

  async function disconnect(): Promise<void> {
    busy.value = true
    error.value = null
    try {
      status.value = (await backendClient.delete<TelegramStatus>('/telegram')).data
      deepLink.value = null
    } catch {
      error.value = 'No se pudo desconectar Telegram.'
    } finally {
      busy.value = false
    }
  }

  onBeforeUnmount(stopPolling)

  return { status, deepLink, busy, error, load, connect, setEnabled, disconnect }
}
