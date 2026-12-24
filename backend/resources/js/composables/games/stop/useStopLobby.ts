import { onMounted, onUnmounted, type Ref } from 'vue'
import { getEchoInstance } from '@js/plugins/echo'
import type { StopLobbyEvent, StopLobbyMeta, StopLobbyRoom } from '@js/types/stop'

const CHANNEL = 'stop.lobby'
/** Mientras el canal no está confirmado (o si Reverb no responde) se sondea como antes. */
const POLL_WITHOUT_LIVE_MS = 10_000
/** Con el canal activo el sondeo es solo una red de seguridad por si se perdió algún aviso. */
const POLL_WITH_LIVE_MS = 30_000

export interface LobbyView { rooms: StopLobbyRoom[]; meta: StopLobbyMeta }

/** Los ids son numéricos (snowflake) y no caben en un number: se comparan por longitud y luego como texto. */
function newestFirst(a: StopLobbyRoom, b: StopLobbyRoom): number {
  if (a.game_id.length !== b.game_id.length) return b.game_id.length - a.game_id.length
  return a.game_id < b.game_id ? 1 : a.game_id > b.game_id ? -1 : 0
}

/**
 * Aplica un aviso del servidor a la lista visible, con las mismas reglas que GET /stop/lobby: más nuevas primero, una
 * sala llena solo se muestra a quien ya está dentro (`mine`) y nunca más de `per_page` salas.
 *
 * `unfiltered` = primera página sin búsqueda ni idioma: ahí una sala nueva sí pertenece a la lista. Con búsqueda,
 * idioma o página > 1 el aviso no dice si la sala nueva encaja ni dónde caería, así que solo se actualizan o quitan
 * las salas que ya se ven; el sondeo de respaldo reconcilia el resto. `total` se mantiene aproximado entre consultas.
 */
export function applyLobbyEvent(view: LobbyView, event: StopLobbyEvent, unfiltered: boolean): LobbyView {
  const present = view.rooms.find((r) => r.game_id === event.game_id)
  const others = view.rooms.filter((r) => r.game_id !== event.game_id)
  const dropped = (): LobbyView => ({ rooms: others, meta: { ...view.meta, total: Math.max(0, view.meta.total - 1) } })

  if (event.action === 'remove') return present ? dropped() : view

  const mine = present?.mine ?? false
  const full = event.room.players >= event.room.max_players && !mine
  if (present) return full ? dropped() : { ...view, rooms: view.rooms.map((r) => (r.game_id === event.game_id ? { ...event.room, mine } : r)) }

  if (!unfiltered || full) return view
  const rooms = [...others, { ...event.room, mine }].sort(newestFirst).slice(0, view.meta.per_page)
  return { rooms, meta: { ...view.meta, total: view.meta.total + 1, last_page: Math.max(view.meta.last_page, Math.ceil((view.meta.total + 1) / view.meta.per_page)) } }
}

/**
 * Mantiene la lista del lobby al día con los avisos de Reverb; `refresh` (consulta completa, con el filtro y la página
 * actuales) queda como respaldo. `isUnfiltered` se evalúa en cada aviso.
 */
export function useStopLobby(view: Ref<LobbyView>, isUnfiltered: () => boolean, refresh: () => Promise<void>): void {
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
        .listen('.stop.lobby.changed', (event: StopLobbyEvent) => { view.value = applyLobbyEvent(view.value, event, isUnfiltered()) })
    } catch {
      // Sin Echo configurado: se queda el sondeo cada 10 s.
    }
  })

  onUnmounted(() => {
    if (timer) clearInterval(timer)
    try { getEchoInstance().leave(CHANNEL) } catch { /* ya cerrado */ }
  })
}
