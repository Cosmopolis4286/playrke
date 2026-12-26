import { onMounted, onUnmounted } from 'vue'
import { router } from '@inertiajs/vue3'

/**
 * Mantiene al día la lista de salas del lobby sin recargar la página entera: cada `intervalMs` (solo con la pestaña
 * visible) y al volver a ella pide únicamente `rooms` y `stats`. Si el servidor tarda o hay una visita en curso, se salta
 * el ciclo en vez de apilar peticiones.
 */
export function useTriviaLobbyRefresh(options: { intervalMs?: number } = {}) {
  const intervalMs = options.intervalMs ?? 25_000
  let timer: ReturnType<typeof setInterval> | null = null
  let reloading = false

  function refresh(): void {
    if (reloading || document.visibilityState !== 'visible') return
    reloading = true
    router.reload({
      only: ['rooms', 'stats'],
      onFinish: () => { reloading = false }
    })
  }

  function onVisible(): void {
    if (document.visibilityState === 'visible') refresh()
  }

  onMounted(() => {
    timer = setInterval(refresh, intervalMs)
    document.addEventListener('visibilitychange', onVisible)
  })

  onUnmounted(() => {
    if (timer) clearInterval(timer)
    timer = null
    document.removeEventListener('visibilitychange', onVisible)
  })

  return { refresh }
}
