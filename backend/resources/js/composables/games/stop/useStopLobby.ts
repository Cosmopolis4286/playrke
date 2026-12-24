import { onMounted, onUnmounted, type Ref } from 'vue'
import { getEchoInstance } from '@js/plugins/echo'
import type { StopLobbyEvent, StopLobbyRoom } from '@js/types/stop'

export const LOBBY_LIMIT = 30
const CHANNEL = 'stop.lobby'
/** Mientras el canal no está confirmado (o si Reverb no responde) se sondea como antes. */
const POLL_WITHOUT_LIVE_MS = 10_000
/** Con el canal activo el sondeo es solo una red de seguridad por si se perdió algún aviso. */
const POLL_WITH_LIVE_MS = 30_000

/** Los ids son numéricos (snowflake) y no caben en un number: se comparan por longitud y luego como texto. */
function newestFirst(a: StopLobbyRoom, b: StopLobbyRoom): number {
  if (a.game_id.length !== b.game_id.length) return b.game_id.length - a.game_id.length
  return a.game_id < b.game_id ? 1 : a.game_id > b.game_id ? -1 : 0
}

/**
 * Aplica un aviso del servidor a la lista de salas abiertas, con las mismas reglas que GET /stop/lobby:
 * las más nuevas primero, un máximo de salas, y una sala llena solo se muestra a quien ya está dentro (`mine`).
 */
export function applyLobbyEvent(rooms: StopLobbyRoom[], event: StopLobbyEvent, limit = LOBBY_LIMIT): StopLobbyRoom[] {
  const others = rooms.filter((r) => r.game_id !== event.game_id)
  if (event.action === 'remove') return others

  const mine = rooms.find((r) => r.game_id === event.game_id)?.mine ?? false
  if (event.room.players >= event.room.max_players && !mine) return others

  return [...others, { ...event.room, mine }].sort(newestFirst).slice(0, limit)
}

/** Mantiene `rooms` al día con los avisos de Reverb; `refresh` (consulta completa) queda como respaldo. */
export function useStopLobby(rooms: Ref<StopLobbyRoom[]>, refresh: () => Promise<void>): void {
  let timer: ReturnType<typeof setInterval> | null = null

  function schedule(ms: number): void {
    if (timer) clearInterval(timer)
    timer = setInterval(() => void refresh(), ms)
  }

  onMounted(() => {
    schedule(POLL_WITHOUT_LIVE_MS)
    try {
      getEchoInstance().private(CHANNEL)
        // Se dispara al suscribirse y en cada reconexión: se resincroniza por si se perdió algo entre medias.
        .subscribed(() => { schedule(POLL_WITH_LIVE_MS); void refresh() })
        .listen('.stop.lobby.changed', (event: StopLobbyEvent) => { rooms.value = applyLobbyEvent(rooms.value, event) })
    } catch {
      // Sin Echo configurado: se queda el sondeo cada 10 s.
    }
  })

  onUnmounted(() => {
    if (timer) clearInterval(timer)
    try { getEchoInstance().leave(CHANNEL) } catch { /* ya cerrado */ }
  })
}
