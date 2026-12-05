import { ref, onMounted, onUnmounted } from 'vue'

/**
 * Reloj alineado con el del servidor.
 *
 * Los vencimientos de cada pregunta los fija el servidor (ms epoch). El cliente
 * solo estima su desfase: cada marca de tiempo del servidor que recibe es una
 * cota inferior del desfase real (se generó antes de llegar), así que se
 * conserva la mayor observada. Un reloj local adelantado o atrasado, o una
 * recarga de página, ya no regalan ni quitan segundos al jugador.
 *
 * `now` se actualiza cada `tickMs` y al volver a la pestaña; `onTick` permite
 * reaccionar a cada avance sin crear más intervalos.
 */
export function useServerClock(initialServerNowMs?: number | null, tickMs = 250) {
  let offsetMs = initialServerNowMs ? initialServerNowMs - Date.now() : 0
  const now = ref(Date.now() + offsetMs)
  const listeners: Array<() => void> = []
  let interval: ReturnType<typeof setInterval> | null = null

  function sync(serverTimestampMs?: number | null): void {
    if (!serverTimestampMs) return
    offsetMs = Math.max(offsetMs, serverTimestampMs - Date.now())
  }

  function serverNow(): number {
    return Date.now() + offsetMs
  }

  function tick(): void {
    now.value = serverNow()
    listeners.forEach((listener) => listener())
  }

  function onTick(listener: () => void): void {
    listeners.push(listener)
  }

  function onVisibilityChange(): void {
    if (document.visibilityState === 'visible') tick()
  }

  onMounted(() => {
    interval = setInterval(tick, tickMs)
    document.addEventListener('visibilitychange', onVisibilityChange)
  })

  onUnmounted(() => {
    if (interval !== null) clearInterval(interval)
    document.removeEventListener('visibilitychange', onVisibilityChange)
  })

  return { now, sync, serverNow, onTick, tick }
}
