import { ref, computed, onMounted, onUnmounted } from 'vue'
import { router } from '@inertiajs/vue3'
import { getEchoInstance } from '@js/plugins/echo'
import { getRoute } from '@js/routes/triviaRoutes'
import { useServerClock } from './useServerClock'
import { triviaPlayApi } from './triviaPlayApi'
import { createFocusTracker } from './focusTracker'
import type {
  Question, QuestionReveal, MyAnswer, PlayerQuestionResult, PowerUpsAvailable, PowerUpType, TriviaPlayProps,
  WsQuestionSent, WsQuestionClosed, WsGameCancelled, WsGameResumed
} from '@js/types/trivia'

/**
 * Estados de la partida vistos por el jugador. Ciclo de cada pregunta:
 * playing → answered (respuesta registrada, esperando al resto) → reveal
 * (respuesta correcta y distribución de la sala) → siguiente | resultados.
 */
export type TriviaPlayStatus = 'waiting' | 'playing' | 'answered' | 'reveal' | 'paused' | 'cancelled' | 'finished'

/** Cómo le fue al jugador en la pregunta revelada. */
export type TriviaOutcome = 'correct' | 'wrong' | 'timeout'

export interface TriviaPlayHooks {
  /** Cada segundo de los últimos 5 de una pregunta abierta. */
  onCountdownSecond?: (secondsLeft: number) => void
  /** Al revelarse la respuesta de una pregunta. */
  onReveal?: (outcome: TriviaOutcome) => void
  /** Al abrirse una pregunta (Battle reinicia su estado por pregunta). */
  onQuestionLoaded?: (index: number) => void
  /** Plazo personal en ms (Battle: el Reloj lo recorta); null = el de la sala. */
  personalTimeLimitMs?: (index: number) => number | null
}

/** Desfase aleatorio (ms) antes de pedir el resultado propio: con salas grandes, todos reciben el cierre a la vez. */
const RESULT_JITTER_MS = 1_200
const RESULT_RETRY_MS = 700
const RESULT_RETRIES = 2

/** Reintentos del envío de una respuesta ante fallos de red (el servidor la rechaza igual si llega fuera de plazo). */
const SUBMIT_RETRIES = 3
const SUBMIT_RETRY_MS = 1_200
/** Desfase aleatorio de la respuesta "sin contestar" al vencer: con salas grandes, todos vencen en el mismo instante. */
const TIMEUP_JITTER_MS = 500
/** Desfase aleatorio antes de recargar el estado: si el tiempo real se atasca, no deben recargar todos a la vez. */
const RESYNC_JITTER_MS = 2_500

/** Margen tras el momento esperado antes de recargar el estado desde el servidor. */
const RESYNC_GRACE_MS = 8_000
const WAITING_RESYNC_MS = 15_000

/** Convierte el payload de una pregunta (WebSocket o props) al formato del cliente. */
function toQuestion(raw: Record<string, any>): Question {
  return {
    ...raw,
    id: raw.question_id ?? raw.id,
    text: raw.question_text ?? raw.text,
    image: raw.image_url ?? raw.image ?? null,
    timeLimit: raw.time_limit_seconds ?? raw.timeLimit ?? 20,
    points: raw.points ?? 100,
    options: raw.options ?? [],
    startedAtMs: raw.started_at_ms ?? raw.startedAtMs ?? null,
    deadlineMs: raw.deadline_ms ?? raw.deadlineMs ?? null
  } as Question
}

/**
 * Estado y reglas del juego en vivo de Trivia: ciclo de cada pregunta, reloj
 * alineado con el servidor, eventos en tiempo real, power-ups y pausa.
 * La página solo compone la presentación a partir de lo que esto expone.
 */
export function useTriviaPlay(props: TriviaPlayProps, hooks: TriviaPlayHooks = {}) {
  const clock = useServerClock(props.serverNowMs)
  // Señal débil para revisión humana (no sanciona): cuántas veces sale de la pestaña con la pregunta abierta.
  const focus = createFocusTracker(document)

  // ── Estado ──────────────────────────────────────────────────────────────────
  const status          = ref<TriviaPlayStatus>(props.game.isPaused ? 'paused' : 'waiting')
  const question        = ref<Question | null>(null)
  const questionIndex   = ref(props.game.currentQuestion)
  const totalQuestions  = ref(props.game.totalQuestions)
  const selectedAnswer  = ref<number | null>(null)
  const hasAnswered     = ref(false)
  const isSubmitting    = ref(false)
  const result          = ref<PlayerQuestionResult | null>(null)
  const reveal          = ref<QuestionReveal | null>(null)
  const score           = ref(props.score ?? 0)
  const deadlineMs      = ref<number | null>(null)
  const totalTime       = ref(0)
  const pausedRemaining = ref<number | null>(null)
  const cancelledReason = ref<string | null>(null)
  const isTogglingPause = ref(false)
  /** El canal en tiempo real está conectado (false mientras reconecta tras haber estado conectado). */
  const connected       = ref(true)
  /** La última respuesta no pudo enviarse (sin red) y la pregunta sigue abierta: puede tocar otra vez. */
  const answerFailed     = ref(false)
  /** Cuántos llevan respondida la pregunta actual (el número que devuelve el servidor al aceptar la respuesta). */
  const answeredProgress = ref<{ answered: number, players: number | null } | null>(null)

  const powerUpsLeft       = ref<PowerUpsAvailable>({ ...(props.powerUps ?? {}) })
  const hiddenOptions      = ref<number[]>([])
  const doublePointsActive = ref(false)
  const usingPowerUp       = ref<PowerUpType | null>(null)

  let statusBeforePause: TriviaPlayStatus = status.value
  let lastProgressAt = Date.now()
  let resyncInFlight = false
  let lastCountdownSecond: number | null = null
  let resyncTimer: ReturnType<typeof setTimeout> | null = null
  let timeUpTimer: ReturnType<typeof setTimeout> | null = null
  let everConnected = false
  let unbindConnection: (() => void) | null = null

  // ── Derivados ───────────────────────────────────────────────────────────────
  const timeLeft = computed(() => {
    if (pausedRemaining.value !== null) return Math.max(0, Math.ceil(pausedRemaining.value / 1000))
    if (deadlineMs.value === null || status.value === 'reveal') return 0
    return Math.max(0, Math.ceil((deadlineMs.value - clock.now.value) / 1000))
  })

  const revealLeft = computed(() =>
    reveal.value ? Math.max(0, Math.ceil((reveal.value.next_question_at_ms - clock.now.value) / 1000)) : 0
  )

  /** Respuesta correcta: solo se conoce con la pregunta cerrada. */
  const correctIndex = computed<number | null>(() =>
    reveal.value?.correct_option_index ?? result.value?.correct_option_index ?? null
  )

  const outcome = computed<TriviaOutcome | null>(() => {
    if (correctIndex.value === null) return null
    if (selectedAnswer.value === null) return 'timeout'
    return selectedAnswer.value === correctIndex.value ? 'correct' : 'wrong'
  })

  const isLastQuestion = computed(() =>
    reveal.value?.is_last_question ?? (totalQuestions.value > 0 && questionIndex.value >= totalQuestions.value)
  )

  const canAnswer = computed(() => status.value === 'playing' && !hasAnswered.value && !isSubmitting.value)

  // ── Ciclo de la pregunta ────────────────────────────────────────────────────
  function markProgress(): void {
    lastProgressAt = Date.now()
  }

  function loadQuestion(q: Question, index: number, total: number, mine?: MyAnswer | null, closed?: QuestionReveal | null): void {
    question.value           = q
    questionIndex.value      = index
    totalQuestions.value     = total
    selectedAnswer.value     = null
    hasAnswered.value        = false
    result.value             = null
    reveal.value             = null
    pausedRemaining.value    = null
    hiddenOptions.value      = []
    doublePointsActive.value = false
    answerFailed.value       = false
    answeredProgress.value   = null
    status.value             = 'playing'
    totalTime.value          = q.timeLimit
    // Sin vencimiento del servidor (payload antiguo): contar desde ahora.
    deadlineMs.value         = q.deadlineMs ?? clock.serverNow() + q.timeLimit * 1000
    const personalLimit      = hooks.personalTimeLimitMs?.(index) ?? null
    if (personalLimit !== null && q.startedAtMs) {
      const personalDeadline = q.startedAtMs + personalLimit
      if (personalDeadline < deadlineMs.value) {
        deadlineMs.value = personalDeadline
        totalTime.value  = personalLimit / 1000
      }
    }
    hooks.onQuestionLoaded?.(index)
    focus.start()
    lastCountdownSecond      = null
    markProgress()

    if (mine && mine.question_id === q.id) {
      selectedAnswer.value = mine.selected_option_index >= 0 ? mine.selected_option_index : null
      hasAnswered.value    = true
      status.value         = 'answered'
      if (mine.is_correct !== undefined && mine.correct_option_index !== undefined) {
        result.value = {
          question_id: mine.question_id,
          is_correct: mine.is_correct,
          points_earned: mine.points_earned ?? 0,
          correct_option_index: mine.correct_option_index,
          current_score: score.value
        }
      }
    }

    if (closed && closed.question_id === q.id) {
      applyReveal(closed, false)
    }

    clock.tick()
  }

  function applyReveal(data: QuestionReveal, notify = true): void {
    reveal.value      = data
    focus.stop()
    hasAnswered.value = true
    status.value      = 'reveal'
    markProgress()
    if (notify && outcome.value) hooks.onReveal?.(outcome.value)
  }

  /** Solo aplica un resultado si corresponde a la pregunta en pantalla. */
  function applyResult(data: PlayerQuestionResult): void {
    if (data.question_id !== question.value?.id) return
    result.value = data
    score.value  = data.current_score
  }

  function onClockTick(): void {
    const now = clock.now.value

    if (status.value === 'playing' && deadlineMs.value !== null) {
      if (!hasAnswered.value && now >= deadlineMs.value) {
        timeUp()
      } else if (timeLeft.value <= 5 && timeLeft.value > 0 && timeLeft.value !== lastCountdownSecond) {
        lastCountdownSecond = timeLeft.value
        hooks.onCountdownSecond?.(timeLeft.value)
      }
    }

    // Red de seguridad: si se perdió un evento en tiempo real (reconexión del
    // WebSocket, pestaña suspendida), se recarga el estado desde el servidor.
    const expectedNextAt =
      status.value === 'reveal' && reveal.value ? reveal.value.next_question_at_ms
        : (status.value === 'playing' || status.value === 'answered') ? deadlineMs.value
          : null
    const stalledFor = Date.now() - lastProgressAt

    if (expectedNextAt !== null && now > expectedNextAt + RESYNC_GRACE_MS && stalledFor > RESYNC_GRACE_MS) {
      resync()
    } else if (status.value === 'waiting' && stalledFor > WAITING_RESYNC_MS) {
      resync()
    }
  }

  function resync(jitterMs = RESYNC_JITTER_MS): void {
    if (resyncInFlight) return
    resyncInFlight = true
    markProgress()
    // Con un desfase aleatorio: si Reverb se atasca, los 1000 clientes no recargan la página a la vez.
    resyncTimer = setTimeout(() => {
      // Si la partida terminó, el servidor redirige a los resultados.
      router.reload({
        onSuccess: (page) => initFromProps(page.props as unknown as TriviaPlayProps),
        onFinish: () => { resyncInFlight = false }
      })
    }, Math.random() * jitterMs)
  }

  /** Al volver a la pestaña tras estar suspendida puede haberse perdido el cierre o la pregunta siguiente. */
  function onVisible(): void {
    if (document.visibilityState !== 'visible') return
    if (['playing', 'answered', 'reveal', 'waiting'].includes(status.value) && Date.now() - lastProgressAt > 3_000) resync(500)
  }

  function initFromProps(p: TriviaPlayProps): void {
    clock.sync(p.serverNowMs)
    score.value = p.score ?? score.value
    if (p.game.isPaused) {
      status.value = 'paused'
      return
    }
    if (p.question) {
      loadQuestion(p.question, p.game.currentQuestion, p.game.totalQuestions, p.myAnswer, p.reveal)
    } else {
      status.value = 'waiting'
    }
  }

  // ── Acciones del jugador ────────────────────────────────────────────────────
  function selectAnswer(index: number): void {
    if (!canAnswer.value) return
    selectedAnswer.value = index
    hasAnswered.value    = true
    status.value         = 'answered'
    answerFailed.value   = false
    void submitAnswer(index)
  }

  function timeUp(): void {
    hasAnswered.value = true
    status.value      = 'answered'
    // "Sin contestar" también se registra (es la señal de que el cliente sigue vivo), pero con un desfase aleatorio:
    // el servidor espera 1 s tras el vencimiento antes de cerrar, de sobra para absorberlo.
    const questionId = question.value?.id
    timeUpTimer = setTimeout(() => {
      if (question.value?.id === questionId) void submitAnswer(-1)
    }, Math.random() * TIMEUP_JITTER_MS)
  }

  /** Función aparte: el análisis de tipos no ve que `status` cambia durante las esperas. */
  const inReveal = (): boolean => status.value === 'reveal'

  async function submitAnswer(optionIndex: number): Promise<void> {
    if (isSubmitting.value || !question.value) return
    isSubmitting.value = true
    const focusSnapshot = focus.snapshot()
    focus.stop()

    const current   = question.value
    const startedAt = current.startedAtMs ?? (deadlineMs.value ?? clock.serverNow()) - totalTime.value * 1000
    answerFailed.value = false

    try {
      // La confirmación no trae el resultado: se pide al cerrarse la pregunta, para no revelar la respuesta antes de
      // tiempo. Un fallo de red se reintenta mientras la pregunta siga siendo esta: antes la respuesta se perdía en
      // silencio y el jugador creía haber respondido.
      for (let attempt = 0; attempt <= SUBMIT_RETRIES; attempt++) {
        try {
          const res = await triviaPlayApi.submitAnswer(props.game.id, current.id, optionIndex, clock.serverNow() - startedAt, focusSnapshot)
          // Cualquier respuesta del servidor que no sea 429/5xx es definitiva (aceptada, ya respondida, cerrada…).
          if (res.status !== 429 && res.status < 500) {
            if (res.ok && typeof res.data.answered_count === 'number' && question.value?.id === current.id) {
              answeredProgress.value = { answered: res.data.answered_count, players: typeof res.data.players === 'number' ? res.data.players : null }
            }
            return
          }
        } catch (err) {
          console.warn('[Trivia] No se pudo enviar la respuesta:', err)
        }
        if (attempt === SUBMIT_RETRIES || question.value?.id !== current.id || inReveal()) break
        await new Promise((resolve) => setTimeout(resolve, SUBMIT_RETRY_MS))
        if (question.value?.id !== current.id || inReveal()) return
      }

      // Se agotaron los reintentos con la pregunta aún abierta: se deja volver a intentar (salvo "sin contestar").
      if (question.value?.id === current.id && status.value === 'answered' && optionIndex >= 0 && timeLeft.value > 0) {
        answerFailed.value = true
        selectedAnswer.value = null
        hasAnswered.value = false
        status.value = 'playing'
      }
    } finally {
      isSubmitting.value = false
    }
  }

  function hasPowerUp(type: PowerUpType): boolean {
    return (powerUpsLeft.value[type] ?? 0) > 0
  }

  async function usePowerUp(type: PowerUpType): Promise<void> {
    if (!canAnswer.value || usingPowerUp.value || !hasPowerUp(type) || !question.value) return
    usingPowerUp.value = type
    const questionId = question.value.id

    try {
      const { ok, data } = await triviaPlayApi.usePowerUp(props.game.id, type)
      if (!ok || !data.success) {
        console.warn('[Trivia] Power-up rechazado:', data.message)
        return
      }

      powerUpsLeft.value = { ...powerUpsLeft.value, [type]: 0 }

      // La pregunta pudo cambiar mientras viajaba la petición.
      if (question.value?.id !== questionId) return

      if (type === 'fifty_fifty' && data.hidden_indexes) {
        hiddenOptions.value = data.hidden_indexes
      } else if (type === 'double_points') {
        doublePointsActive.value = true
      } else if (type === 'extra_time' && data.bonus_ms && deadlineMs.value !== null) {
        deadlineMs.value += data.bonus_ms
        totalTime.value  += Math.round(data.bonus_ms / 1000)
      } else if (type === 'skip') {
        hasAnswered.value = true
        status.value      = 'answered'
      }
    } catch (err) {
      console.warn('[Trivia] Error usando power-up:', err)
    } finally {
      usingPowerUp.value = null
    }
  }

  async function togglePause(): Promise<void> {
    if (isTogglingPause.value) return
    isTogglingPause.value = true
    try {
      await triviaPlayApi.setPaused(props.game.id, status.value !== 'paused')
    } catch (err) {
      console.warn('[Trivia] Error al pausar/reanudar:', err)
    } finally {
      isTogglingPause.value = false
    }
  }

  // ── Tiempo real ─────────────────────────────────────────────────────────────
  const echo          = getEchoInstance()
  const roomChannel   = `trivia.room.${props.room.id}`

  function subscribe(): void {
    try {
      echo.private(roomChannel)
        .listen('.trivia.question.sent', (data: WsQuestionSent) => {
          clock.sync(data.server_timestamp)
          const q = toQuestion(data.question as unknown as Record<string, any>)
          if (question.value?.id === q.id) return // duplicado
          loadQuestion(q, data.question_index, data.total_questions)
        })
        .listen('.trivia.question.closed', (data: WsQuestionClosed) => {
          clock.sync(data.server_timestamp)
          if (data.question_id === question.value?.id) {
            applyReveal(data)
            scheduleResult(data.question_id)
          }
        })
        .listen('.trivia.game.finished', () => {
          status.value = 'finished'
          window.location.href = getRoute('playResults', { gameId: props.game.id })
        })
        .listen('.trivia.game.cancelled', (data: WsGameCancelled) => {
          status.value          = 'cancelled'
          cancelledReason.value = data.reason
        })
        .listen('.trivia.game.paused', () => {
          if (['paused', 'cancelled', 'finished'].includes(status.value)) return
          statusBeforePause     = status.value
          pausedRemaining.value = deadlineMs.value !== null ? Math.max(0, deadlineMs.value - clock.serverNow()) : null
          status.value          = 'paused'
          markProgress()
        })
        .listen('.trivia.game.resumed', (data: WsGameResumed) => {
          if (status.value !== 'paused') return
          clock.sync(data.server_timestamp)
          if (data.deadline_ms) {
            deadlineMs.value = data.deadline_ms
          } else if (pausedRemaining.value !== null) {
            deadlineMs.value = clock.serverNow() + pausedRemaining.value
          }
          pausedRemaining.value = null
          status.value = statusBeforePause === 'paused' ? 'playing' : statusBeforePause
          markProgress()
        })

    } catch (err) {
      console.warn('[Trivia] Tiempo real no disponible:', err)
    }
  }

  let resultTimer: ReturnType<typeof setTimeout> | null = null

  /** Pide mi resultado de la pregunta cerrada (acierto, puntos, puntaje) con un desfase aleatorio y algún reintento. */
  function scheduleResult(questionId: string, attempt = 0): void {
    if (resultTimer) clearTimeout(resultTimer)
    const wait = attempt === 0 ? Math.random() * RESULT_JITTER_MS : RESULT_RETRY_MS * attempt
    resultTimer = setTimeout(async () => {
      if (question.value?.id !== questionId || result.value) return
      try {
        const { ok, data } = await triviaPlayApi.getMyResult(props.game.id, questionId)
        if (ok && data.success) {
          applyResult({
            question_id: questionId,
            is_correct: !!data.is_correct,
            points_earned: data.points_earned ?? 0,
            correct_option_index: data.correct_option_index ?? 0,
            current_score: data.current_score ?? score.value
          })
          return
        }
      } catch { /* sin red: se reintenta */ }
      if (attempt < RESULT_RETRIES) scheduleResult(questionId, attempt + 1)
    }, wait)
  }

  /** Sigue el estado del socket para avisar al jugador; los datos siguen llegando por la resincronización HTTP. */
  function onConnectionState(state: { current: string }): void {
    if (state.current === 'connected') {
      const wasDown = everConnected && !connected.value
      everConnected = true
      connected.value = true
      if (wasDown) resync(1_000) // se pudieron perder avisos mientras estuvo caído
    } else if (everConnected) {
      connected.value = false
    }
  }

  function watchConnection(): void {
    try {
      const connection = (echo as unknown as { connector?: { pusher?: { connection?: { state?: string; bind: (e: string, fn: (s: { current: string }) => void) => void; unbind: (e: string, fn: (s: { current: string }) => void) => void } } } }).connector?.pusher?.connection
      if (!connection) return
      everConnected = connection.state === 'connected'
      connection.bind('state_change', onConnectionState)
      unbindConnection = () => connection.unbind('state_change', onConnectionState)
    } catch { /* sin Echo: no hay aviso de conexión */ }
  }

  function unsubscribe(): void {
    unbindConnection?.()
    if (resyncTimer) clearTimeout(resyncTimer)
    if (timeUpTimer) clearTimeout(timeUpTimer)
    document.removeEventListener('visibilitychange', onVisible)
    try { echo.leave(roomChannel) } catch { /* ya cerrado */ }
    if (resultTimer) clearTimeout(resultTimer)
  }

  clock.onTick(onClockTick)

  onMounted(() => {
    subscribe()
    watchConnection()
    document.addEventListener('visibilitychange', onVisible)
    focus.attach()
    initFromProps(props)
  })

  onUnmounted(() => {
    unsubscribe()
    focus.detach()
  })

  return {
    // estado
    status, question, questionIndex, totalQuestions, selectedAnswer, hasAnswered, isSubmitting,
    result, reveal, score, timeLeft, totalTime, revealLeft, cancelledReason, isTogglingPause, connected, answerFailed, answeredProgress,
    powerUpsLeft, hiddenOptions, doublePointsActive, usingPowerUp,
    // derivados
    correctIndex, outcome, isLastQuestion, canAnswer,
    // acciones
    selectAnswer, usePowerUp, hasPowerUp, togglePause
  }
}
