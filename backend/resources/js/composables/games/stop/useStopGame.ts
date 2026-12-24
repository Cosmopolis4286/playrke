import { ref, computed, onMounted, onUnmounted } from 'vue'
import { getEchoInstance } from '@js/plugins/echo'
import { useServerClock } from '@js/composables/games/trivia/play/useServerClock'
import { stopApi } from './stopApi'
import { stopText, type StopT } from './stopText'
import type { StopReveal, StopRound, StopSnapshot, StopStanding } from '@js/types/stop'

/**
 * Estado de una partida de Stop en el cliente. El servidor manda: el cliente
 * pinta el último estado recibido (HTTP al entrar/reconectar, websocket después)
 * y solo calcula cuenta atrás con el reloj alineado al servidor.
 */
export function useStopGame(gameId: string, t: StopT = stopText('es')) {
  const clock = useServerClock(null)
  const status = ref<StopSnapshot['game']['status']>('waiting')
  const round = ref<StopRound | null>(null)
  const standings = ref<StopStanding[]>([])
  const reveal = ref<StopReveal | null>(null)
  const room = ref<StopSnapshot['room']>(null)
  const answers = ref<Record<string, string>>({})
  const myVotes = ref<Record<string, 'approve' | 'reject'>>({})
  const error = ref<string | null>(null)
  const loading = ref(true)
  const stopping = ref(false)

  const saveTimers: Record<string, ReturnType<typeof setTimeout>> = {}
  let channelName = ''

  function applySnapshot(s: StopSnapshot): void {
    clock.sync(s.server_now_ms)
    room.value = s.room ?? null
    status.value = s.game.status
    standings.value = s.standings
    round.value = s.round
    reveal.value = s.reveal
    answers.value = { ...(s.my_answers ?? {}) }
    myVotes.value = { ...(s.my_votes ?? {}) }
  }

  async function refresh(): Promise<void> {
    const res = await stopApi.show<StopSnapshot & { message?: string }>(gameId)
    if (res.ok) applySnapshot(res.data)
    else error.value = res.data.message ?? t('err.load')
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

  /** ¡STOP! se habilita pasados unos segundos desde que arranca la ronda (frena a los bots). */
  const stopReady = computed(() => !!round.value && clock.now.value >= (round.value.stop_allowed_at_ms ?? 0))

  const writing = computed(() => !!round.value && round.value.status !== 'closed' && countdown.value === 0 && remaining.value > 0)

  const allFilled = computed(() => !!round.value && round.value.categories.every((c) => (answers.value[c.id] ?? '').trim() !== ''))

  /** Guarda cada categoría ~400 ms después de dejar de escribir; el servidor valida todo. */
  function setAnswer(categoryId: string, text: string): void {
    answers.value = { ...answers.value, [categoryId]: text }
    clearTimeout(saveTimers[categoryId])
    saveTimers[categoryId] = setTimeout(() => void flush(categoryId), 400)
  }

  async function flush(categoryId: string): Promise<void> {
    if (!round.value) return
    const res = await stopApi.answer(round.value.id, categoryId, answers.value[categoryId] ?? '')
    if (!res.ok && res.status !== 409) error.value = res.data.message ?? t('err.save')
  }

  /** Antes de ¡STOP! se envían las respuestas pendientes para no perder la última palabra. */
  async function pressStop(): Promise<void> {
    if (!round.value || stopping.value) return
    stopping.value = true
    error.value = null
    await Promise.all(Object.keys(saveTimers).map((id) => { clearTimeout(saveTimers[id]); return flush(id) }))
    const res = await stopApi.stop(round.value.id)
    if (!res.ok) error.value = res.data.message ?? t('err.stop')
    stopping.value = false
  }

  /** Vota una palabra desconocida; no cambia los puntos de la ronda, enseña al diccionario. */
  async function vote(wordId: string, value: 'approve' | 'reject'): Promise<void> {
    const res = await stopApi.vote(wordId, value)
    if (res.ok) myVotes.value = { ...myVotes.value, [wordId]: value }
    else error.value = res.data.message ?? t('err.vote')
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

  function listen(): void {
    channelName = `stop.game.${gameId}`
    getEchoInstance().private(channelName)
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
      .listen('.stop.round.closed', (e: StopReveal & { server_timestamp: number }) => {
        clock.sync(e.server_timestamp)
        reveal.value = e
        standings.value = e.standings
        if (round.value) round.value = { ...round.value, status: 'closed' }
      })
      .listen('.stop.game.finished', (e: { standings: StopStanding[] }) => {
        status.value = 'finished'
        standings.value = e.standings
      })
  }

  onMounted(async () => {
    await refresh()
    listen()
    // Red de seguridad: si se perdió un evento, se resincroniza cada 15 s.
    scheduleResync()
  })
  let resync: ReturnType<typeof setTimeout> | null = null

  /** En la sala de espera nadie avisa por tiempo real quién entra: se consulta cada 4 s; después cada 15 s. */
  function scheduleResync(): void {
    resync = setTimeout(async () => {
      await refresh()
      scheduleResync()
    }, status.value === 'waiting' ? 4000 : 15000)
  }

  onUnmounted(() => {
    if (resync) clearTimeout(resync)
    Object.values(saveTimers).forEach(clearTimeout)
    try { getEchoInstance().leave(channelName) } catch { /* ya cerrado */ }
  })

  return { room, status, round, standings, reveal, answers, myVotes, vote, error, loading, stopping, countdown, remaining, writing, allFilled, stopReady, leaveRoom, setAnswer, pressStop, start, refresh }
}
