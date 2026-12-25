import { ref } from 'vue'
import { getEchoInstance } from '@js/plugins/echo'
import type { Player, WsPlayerJoined, WsPlayersJoined, WsPlayerLeft, WsGameStarted } from '@js/types/trivia'

interface EchoDeps {
  roomId: string
  roomCode: string
  onPlayerJoined: (player: Player) => void
  onPlayerLeft: (playerId: string) => void
  /** Entraron más jugadores de los que caben en un aviso: hay que recargar la lista completa. */
  onPlayersOverflow?: () => void
  onGameStarted: (gameId: string) => void
}

/**
 * Suscripción al canal PRIVADO de la sala de espera de Trivia (Echo/Reverb): solo inscritos.
 * Laravel Echo antepone '.' al broadcastAs() — los nombres deben coincidir
 * exactamente con broadcastAs() del evento PHP.
 */
export function useTriviaRoomEcho(deps: EchoDeps) {
  const { roomId, roomCode, onPlayerJoined, onPlayerLeft, onPlayersOverflow, onGameStarted } = deps

  const connectionStatus = ref<'connected' | 'disconnected' | 'reconnecting'>('disconnected')
  const echo = getEchoInstance()
  const channelName = `trivia.room.${roomId}`
  let channel: any = null

  function subscribe() {
    // Canal privado: solo para inscritos. Suscribir de nuevo es inofensivo (se ignora si ya hay canal).
    if (channel) return
    try {
      channel = echo.private(channelName)

      channel
        .listen('.trivia.player.joined', (data: WsPlayerJoined) => {
          onPlayerJoined({
            id: data.player.id,
            name: data.player.name,
            roomCode,
            teamId: data.player.teamId ?? null,
            joinedAt: new Date().toISOString()
          })
        })
        .listen('.trivia.players.joined', (data: WsPlayersJoined) => {
          data.players.forEach((p) => onPlayerJoined({
            id: p.id,
            name: p.name,
            roomCode,
            teamId: p.teamId ?? null,
            joinedAt: new Date().toISOString()
          }))
          if (data.overflow > 0) onPlayersOverflow?.()
        })
        .listen('.trivia.player.left', (data: WsPlayerLeft) => {
          onPlayerLeft(data.player_id)
        })
        .listen('.trivia.game.started', (data: WsGameStarted) => {
          onGameStarted(data.game_id)
        })

      const conn = (echo.connector as any).pusher?.connection
      if (conn) {
        conn.bind('connected',    () => { connectionStatus.value = 'connected' })
        conn.bind('disconnected', () => { connectionStatus.value = 'disconnected' })
        conn.bind('unavailable',  () => { connectionStatus.value = 'disconnected' })
        conn.bind('connecting',   () => { connectionStatus.value = 'reconnecting' })

        const state: string = conn.state ?? ''
        if (state === 'connected') connectionStatus.value = 'connected'
        else if (['connecting', 'reconnecting'].includes(state)) connectionStatus.value = 'reconnecting'
      }
    } catch (err) {
      console.warn('[WaitingRoom] Echo no disponible:', err)
      connectionStatus.value = 'disconnected'
    }
  }

  function unsubscribe() {
    try { echo.leave(channelName) } catch { /* ya cerrado */ }
    channel = null
  }

  return { connectionStatus, subscribe, unsubscribe }
}
