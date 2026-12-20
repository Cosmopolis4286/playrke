import { ref, type Ref } from 'vue'
import backendClient from '@/js/plugins/axios'
import type { ExternalPlayerStatus } from '@js/Components/games/bingo/views/inGame/ExternalPlayerStatusNotices.vue'

export interface UseExternalPlayerStatusOptions {
  /** `/bingo/external/{link}` — ver Game/Index.vue. */
  apiBase: Ref<string>
  initial: ExternalPlayerStatus | null | undefined
  /** Milisegundos entre consultas mientras la pestaña está visible. */
  intervalMs?: number
  /** Se llama con el número de premios que pasaron a 'entregado' desde la última consulta. */
  onDelivered?: (newlyDelivered: number) => void
}

/**
 * Mantiene al día el estado de compra/premios de un jugador externo (pagos
 * en revisión o rechazados, premios y a quién acudir) sin recargar la
 * página: antes solo llegaba con la carga inicial, así que un premio
 * aprobado o un pago rechazado no se veía hasta recargar el enlace.
 *
 * Sondeo liviano (GET /status, sin caché) que se pausa con la pestaña oculta
 * y se actualiza de inmediato al volver. Un fallo de red conserva el último
 * estado conocido.
 */
function deliveredCount(s: ExternalPlayerStatus | null): number {
  return s?.prizes.filter(p => p.status === 'claimed').length ?? 0
}

export function useExternalPlayerStatus(options: UseExternalPlayerStatusOptions) {
  const { apiBase, initial, intervalMs = 30_000, onDelivered } = options

  const status = ref<ExternalPlayerStatus | null>(initial ?? null)
  let timer: ReturnType<typeof setInterval> | null = null
  let inFlight = false

  async function refresh() {
    if (inFlight) return
    inFlight = true
    try {
      const { data } = await backendClient.get<{ success: boolean, data: ExternalPlayerStatus }>(
        `${apiBase.value}/status`
      )
      if (data.success && data.data) {
        const before = deliveredCount(status.value)
        status.value = data.data
        const delta = deliveredCount(data.data) - before
        if (delta > 0) onDelivered?.(delta)
      }
    } catch {
      // Se conserva el último estado: la próxima vuelta reintenta.
    } finally {
      inFlight = false
    }
  }

  function onVisibility() {
    if (document.visibilityState === 'visible') void refresh()
  }

  function start() {
    if (timer) return
    timer = setInterval(() => {
      if (document.visibilityState === 'visible') void refresh()
    }, intervalMs)
    document.addEventListener('visibilitychange', onVisibility)
  }

  function stop() {
    if (timer) clearInterval(timer)
    timer = null
    document.removeEventListener('visibilitychange', onVisibility)
  }

  return { status, refresh, start, stop }
}
