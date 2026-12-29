import { ref, computed, onMounted, onUnmounted, watch } from 'vue'
import { getEchoInstance } from '@js/plugins/echo'
import { useServerClock } from '@js/composables/games/trivia/play/useServerClock'
import { stopApi } from './stopApi'
import { stopText, type StopT } from './stopText'
import type { StopReveal, StopRound, StopSnapshot, StopStanding, StopViewer } from '@js/types/stop'

/**
 * Estado de una partida de Stop en el cliente. El servidor manda: el cliente
 * pinta el último estado recibido (HTTP al entrar/reconectar, websocket después)
 * y solo calcula cuenta atrás con el reloj alineado al servidor.
 */
/** Desfase máximo antes de pedir la revisión tras el aviso de cierre (reparte la carga de una sala llena). */
const REFRESH_JITTER_MS = 1500

export function useStopGame(gameId: string, t: StopT = stopText('es'), myUserId = '') {
  const clock = useServerClock(null)
  const status = ref<StopSnapshot['game']['status']>('waiting')
  const round = ref<StopRound | null>(null)
  const standings = ref<StopStanding[]>([])
  const reveal = ref<StopReveal | null>(null)
  const room = ref<StopSnapshot['room']>(null)
  /** Quién mira. Un espectador solo ve: la pantalla no le ofrece responder, ¡STOP!, votar ni reportar. */
  const viewer = ref<StopViewer>('player')
  const spectating = computed(() => viewer.value === 'spectator')
  const answers = ref<Record<string, string>>({})
  const myVotes = ref<Record<string, 'approve' | 'reject'>>({})
  /** Respuestas de esta revisión que ya reporté. */
  const reported = ref<Record<string, true>>({})
  const error = ref<string | null>(null)
  const loading = ref(true)
  const stopping = ref(false)
  /** El canal en tiempo real está conectado (false mientras reconecta tras haber estado conectado). */
  const connected = ref(true)
  /** Sala de revancha abierta de esta partida terminada (la crea el anfitrión). */
  const rematchGameId = ref<string | null>(null)
  /** XP y logros de esta partida, una vez terminada (null mientras no hay o no hubo recompensa). */
  const rewards = ref<{ xp: number; won: boolean; achievements: string[] } | null>(null)
  /** Me expulsaron de esta sala: la pantalla lo dice y deja de consultar el estado (ya no participo). */
  const removed = ref(false)

  const saveTimers: Record<string, ReturnType<typeof setTimeout>> = {}
  /** Categorías con texto escrito que aún no llegó al servidor: un resync no debe pisarlas. */
  const unsaved = new Set<string>()
  let channelName = ''
  let subscribedOnce = false
  let revealTimer: ReturnType<typeof setTimeout> | null = null

  function applySnapshot(s: StopSnapshot): void {
    clock.sync(s.server_now_ms)
    room.value = s.room ?? null
    viewer.value = s.viewer ?? 'player'
    status.value = s.game.status
    rematchGameId.value = s.game.rematch_game_id ?? null
    rewards.value = s.my_rewards ?? null
    standings.value = s.standings
    round.value = s.round
    reveal.value = s.reveal
    const keep: Record<string, string> = {}
    for (const id of unsaved) if (id in answers.value) keep[id] = answers.value[id]
    answers.value = { ...(s.my_answers ?? {}), ...keep }
    myVotes.value = { ...(s.my_votes ?? {}) }
    reported.value = Object.fromEntries((s.my_reports ?? []).map((id) => [id, true as const]))
  }

  async function refresh(): Promise<void> {
    if (removed.value) return
    const res = await stopApi.show<StopSnapshot & { message?: string }>(gameId)
    if (res.ok) {
      applySnapshot(res.data)
      if (error.value === t('err.load')) error.value = null // la conexión volvió
    } else error.value = res.data.message ?? t('err.load')
    loading.value = false
  }

  /** Segundos que faltan para que empiece la ronda (cuenta regresiva), 0 si ya empezó. */
  const countdown = computed(() => (round.value && round.value.status === 'open'
    ? Math.max(0, Math.ceil((round.value.started_at_ms - clock.now.value) / 1000)) : 0))

  /** Segundos que quedan de ronda (usa el margen de gracia tras ¡STOP!). */
  const remaining = computed(() => {
    if (!round.value || round.value.status === 'closed') return 0
    const end = round.value.grace_ends_at_ms ?? round.value.ends_at_ms
    return Math.max(0, Math.ceil((end - clock.now.value) / 1000))
  })

  /** Segundos que faltan para que acabe la revisión (0 si no hay o ya pasó). */
  const nextIn = computed(() => (reveal.value?.next_round_at_ms
    ? Math.max(0, Math.ceil((reveal.value.next_round_at_ms - clock.now.value) / 1000)) : 0))

  /** ¡STOP! se habilita pasados unos segundos desde que arranca la ronda (frena a los bots). */
  const stopReady = computed(() => !!round.value && clock.now.value >= (round.value.stop_allowed_at_ms ?? 0))

  const writing = computed(() => !!round.value && round.value.status !== 'closed' && countdown.value === 0 && remaining.value > 0)

  const allFilled = computed(() => !!round.value && round.value.categories.every((c) => (answers.value[c.id] ?? '').trim() !== ''))

  /** Guarda cada categoría ~400 ms después de dejar de escribir; el servidor valida todo. */
  function setAnswer(categoryId: string, text: string): void {
    answers.value = { ...answers.value, [categoryId]: text }
    unsaved.add(categoryId)
    clearTimeout(saveTimers[categoryId])
    // En el último segundo no se espera: la petición tarda en llegar y el servidor solo tolera unos 800 ms tras el vencimiento.
    saveTimers[categoryId] = setTimeout(() => void flush(categoryId), remaining.value <= 1 ? 0 : 400)
  }

  /** Reintentos de un guardado que falló por la red o el servidor (no por plazo vencido). */
  const retries: Record<string, number> = {}
  const MAX_RETRIES = 4
  const RETRY_MS = 1500

  async function flush(categoryId: string): Promise<void> {
    if (!round.value) return
    const roundId = round.value.id
    const sent = answers.value[categoryId] ?? ''
    const res = await stopApi.answer(roundId, categoryId, sent)
    const current = round.value?.id === roundId && (answers.value[categoryId] ?? '') === sent
    // 409 = fuera de plazo: reintentar no sirve. Con otro fallo el texto sigue pendiente y se reintenta.
    if (res.ok || res.status === 409) {
      if (current) unsaved.delete(categoryId)
      delete retries[categoryId]
    } else if (current && (retries[categoryId] = (retries[categoryId] ?? 0) + 1) <= MAX_RETRIES) {
      clearTimeout(saveTimers[categoryId])
      saveTimers[categoryId] = setTimeout(() => void flush(categoryId), RETRY_MS)
    }
    if (!res.ok && res.status !== 409 && res.status !== 0) error.value = res.data.message ?? t('err.save')
  }

  /** Envía ya todo lo pendiente (al salir de una casilla o al agotarse el tiempo). */
  function flushPending(): void {
    for (const id of [...unsaved]) {
      clearTimeout(saveTimers[id])
      void flush(id)
    }
  }

  // Al quedar un segundo se envía lo escrito sin esperar al retraso de 400 ms.
  watch(remaining, (seconds) => { if (round.value && round.value.status !== 'closed' && seconds <= 1) flushPending() })

  /** Antes de ¡STOP! se envían las respuestas pendientes para no perder la última palabra. */
  async function pressStop(): Promise<void> {
    if (!round.value || stopping.value) return
    stopping.value = true
    error.value = null
    try {
      await Promise.all(Object.keys(saveTimers).map((id) => { clearTimeout(saveTimers[id]); return flush(id) }))
      const res = await stopApi.stop(round.value.id)
      if (!res.ok) error.value = res.data.message ?? t('err.stop')
    } finally {
      stopping.value = false
    }
  }

  /** Vota una palabra desconocida; no cambia los puntos de la ronda, enseña al diccionario. */
  async function vote(wordId: string, value: 'approve' | 'reject'): Promise<void> {
    const res = await stopApi.vote(wordId, value)
    if (res.ok) myVotes.value = { ...myVotes.value, [wordId]: value }
    else error.value = res.data.message ?? t('err.vote')
  }

  /** Reporta la respuesta de otro jugador; queda marcada para no ofrecer el botón de nuevo. */
  async function reportAnswer(answerId: string, reason: 'offensive' | 'spam' | 'other'): Promise<void> {
    const res = await stopApi.reportAnswer(answerId, reason)
    if (res.ok) reported.value = { ...reported.value, [answerId]: true }
    else error.value = res.data.message ?? t('err.report')
  }

  async function start(): Promise<void> {
    const res = await stopApi.start(gameId)
    if (!res.ok) error.value = res.data.message ?? t('err.start')
  }

  /** El anfitrión cancela la sala o un jugador sale de ella; en ambos casos se vuelve a la entrada. */
  async function leaveRoom(): Promise<void> {
    const res = room.value?.is_host ? await stopApi.cancel(gameId) : await stopApi.leave(gameId)
    if (res.ok) window.location.href = '/stop'
    else error.value = res.data.message ?? t('err.leave')
  }

  /** El anfitrión expulsa a un jugador de la sala de espera. La lista se actualiza con el aviso de jugadores. */
  async function kick(userId: string): Promise<void> {
    const res = await stopApi.kick(gameId, userId)
    if (res.ok) standings.value = standings.value.filter((s) => s.user_id !== userId)
    else error.value = res.data.message ?? t('err.kick')
  }

  /** El anfitrión crea la revancha (mismos ajustes) y entra a ella. */
  async function startRematch(): Promise<void> {
    const res = await stopApi.rematch(gameId)
    if (res.ok && res.data.game_id) window.location.href = `/stop/play/${res.data.game_id}`
    else error.value = res.data.message ?? t('err.rematch')
  }

  /** Un jugador de esta partida entra a la revancha ya creada. */
  async function joinRematch(): Promise<void> {
    const res = await stopApi.joinRematch(gameId)
    if (res.ok && res.data.game_id) window.location.href = `/stop/play/${res.data.game_id}`
    else error.value = res.data.message ?? t('err.rematch')
  }

  /** Sale de la sala (el anfitrión la pasa al siguiente jugador) o abandona la partida en curso; vuelve a la entrada. */
  async function leaveGame(): Promise<void> {
    const res = await stopApi.leave(gameId)
    if (res.ok) window.location.href = '/stop'
    else error.value = res.data.message ?? t('err.leave')
  }

  /** Sigue el estado de la conexión del socket para avisar al jugador (los datos siguen llegando por el resync HTTP). */
  function watchConnection(): void {
    try {
      const connection = (getEchoInstance() as unknown as { connector?: { pusher?: { connection?: { state?: string; bind: (e: string, fn: (s: { current: string }) => void) => void; unbind: (e: string, fn: (s: { current: string }) => void) => void } } } }).connector?.pusher?.connection
      if (!connection) return
      everConnected = connection.state === 'connected'
      connection.bind('state_change', onConnectionState)
      unbindConnection = () => connection.unbind('state_change', onConnectionState)
    } catch { /* sin Echo: no hay aviso de conexión */ }
  }

  /** Solo se avisa tras haber estado conectado: durante la conexión inicial no hay nada que reconectar. */
  let everConnected = false

  function onConnectionState(state: { current: string }): void {
    if (state.current === 'connected') {
      everConnected = true
      connected.value = true
      void refresh() // se perdieron avisos mientras estuvo caído
    } else if (everConnected) {
      connected.value = false
    }
  }

  function listen(): void {
    channelName = `stop.game.${gameId}`
    watchConnection()
    getEchoInstance().private(channelName)
      // Cada reconexión resincroniza: un aviso perdido costaba hasta 15 s de ronda. La primera suscripción no (ya se cargó).
      .subscribed(() => {
        if (subscribedOnce) void refresh()
        subscribedOnce = true
      })
      .listen('.stop.round.started', (e: { round: StopRound; server_timestamp: number }) => {
        clock.sync(e.server_timestamp)
        status.value = 'playing'
        round.value = e.round
        reveal.value = null
        answers.value = {}
      })
      .listen('.stop.stop.pressed', (e: { grace_ends_at_ms: number; server_timestamp: number }) => {
        clock.sync(e.server_timestamp)
        if (round.value) round.value = { ...round.value, status: 'stopped', grace_ends_at_ms: e.grace_ends_at_ms }
      })
      .listen('.stop.round.closed', (e: Partial<StopReveal> & { server_timestamp: number }) => {
        clock.sync(e.server_timestamp)
        if (round.value) round.value = { ...round.value, status: 'closed' }
        if (e.answers && e.standings) {
          // Formato completo (servidores anteriores): la revisión viaja en el propio aviso.
          reveal.value = e as StopReveal
          standings.value = e.standings
        } else {
          // Aviso liviano: Reverb corta a 10 KB y la revisión de una sala llena lo supera. Se pide por HTTP, con un
          // pequeño desfase al azar para que 50 clientes no lleguen a la vez.
          refreshSoon()
        }
      })
      .listen('.stop.game.finished', (e: { standings?: StopStanding[]; status?: string }) => {
        // `cancelled`: la partida se canceló por inactividad de todos (no hay ranking que mostrar).
        status.value = e.status === 'cancelled' ? 'cancelled' : 'finished'
        if (e.standings) standings.value = e.standings
        else refreshSoon()
      })
      // Sala de espera: entra o sale alguien. El aviso trae la lista de nombres; no hace falta consultar.
      .listen('.stop.player.removed', (e: { user_id: string }) => {
        if (myUserId && e.user_id === myUserId) {
          removed.value = true
          error.value = null
        }
      })
      .listen('.stop.rematch.ready', (e: { rematch_game_id: string }) => {
        rematchGameId.value = e.rematch_game_id
      })
      .listen('.stop.players.changed', (e: { players: Array<{ user_id: string; name: string }>; host_changed?: boolean }) => {
        // Cambió el anfitrión (botones y código de la sala) o alguien abandonó la partida (puntos y estado): se pide el estado.
        if (e.host_changed || status.value !== 'waiting') refreshSoon()
        else standings.value = e.players.map((p) => ({ ...p, total_score: 0, position: null }))
      })
  }

  onMounted(async () => {
    await refresh()
    listen()
    // Red de seguridad: si se perdió un evento, se resincroniza cada 15 s.
    scheduleResync()
    document.addEventListener('visibilitychange', onVisible)
  })
  let resync: ReturnType<typeof setTimeout> | null = null
  let unbindConnection: (() => void) | null = null

  /** Pide el estado completo poco después de un aviso liviano, con desfase al azar. */
  function refreshSoon(): void {
    if (revealTimer) clearTimeout(revealTimer)
    revealTimer = setTimeout(() => void refresh(), Math.random() * REFRESH_JITTER_MS)
  }

  /**
   * La sala de espera se mantiene con los avisos de entrada y salida; la consulta cada 15 s es solo la red de seguridad
   * (antes era cada 4 s por jugador). En juego, cada 15 s, o antes si el vencimiento de la ronda está cerca (por si se
   * perdió el aviso de cierre).
   */
  function scheduleResync(): void {
    resync = setTimeout(async () => {
      try {
        await refresh()
      } finally {
        scheduleResync() // un fallo puntual no debe apagar la red de seguridad
      }
    }, nextResyncMs())
  }

  /** Al volver a la pestaña (o desbloquear el móvil) el socket pudo perder avisos: se pide el estado ya. */
  function onVisible(): void {
    if (document.visibilityState === 'visible') void refresh()
  }

  function nextResyncMs(): number {
    const r = round.value
    if (r && r.status !== 'closed') {
      const end = r.grace_ends_at_ms ?? r.ends_at_ms
      const untilEnd = end - clock.now.value + 2500
      if (untilEnd > 0) return Math.max(2000, Math.min(15000, untilEnd))
    }
    return 15000
  }

  onUnmounted(() => {
    document.removeEventListener('visibilitychange', onVisible)
    unbindConnection?.()
    if (resync) clearTimeout(resync)
    if (revealTimer) clearTimeout(revealTimer)
    Object.values(saveTimers).forEach(clearTimeout)
    try { getEchoInstance().leave(channelName) } catch { /* ya cerrado */ }
  })

  return { room, viewer, spectating, status, round, standings, reveal, answers, myVotes, vote, reported, reportAnswer, error, loading, stopping, countdown, remaining, nextIn, connected, writing, allFilled, stopReady, rematchGameId, rewards, removed, kick, startRematch, joinRematch, leaveRoom, leaveGame, setAnswer, flushPending, pressStop, start, refresh }
}
