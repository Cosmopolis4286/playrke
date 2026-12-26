import { beforeEach, describe, expect, it, vi } from 'vitest'

// Ciclo de vida de Vue: se capturan los hooks para dispararlos a mano.
const mounted: Array<() => unknown> = []
const unmounted: Array<() => unknown> = []
vi.mock('vue', async (orig) => ({
  ...(await orig<typeof import('vue')>()),
  onMounted: (fn: () => unknown) => { mounted.push(fn) },
  onUnmounted: (fn: () => unknown) => { unmounted.push(fn) }
}))

const reload = vi.fn()
vi.mock('@inertiajs/vue3', () => ({ router: { reload: (opts: unknown) => reload(opts) } }))
vi.mock('@js/routes/triviaRoutes', () => ({ getRoute: () => '/x' }))

const handlers: Record<string, (payload: unknown) => void> = {}
const channel = { listen(event: string, fn: (payload: unknown) => void) { handlers[event] = fn; return channel } }
const stateListeners: Array<(s: { current: string }) => void> = []
const connection = {
  state: 'connected',
  bind: vi.fn((_e: string, fn: (s: { current: string }) => void) => { stateListeners.push(fn) }),
  unbind: vi.fn((_e: string, fn: (s: { current: string }) => void) => { stateListeners.splice(stateListeners.indexOf(fn), 1) })
}
vi.mock('@js/plugins/echo', () => ({
  getEchoInstance: () => ({ private: () => channel, leave: vi.fn(), connector: { pusher: { connection } } })
}))

const api = vi.hoisted(() => ({ submitAnswer: vi.fn(), getMyResult: vi.fn(), usePowerUp: vi.fn(), setPaused: vi.fn() }))
vi.mock('./triviaPlayApi', () => ({ triviaPlayApi: api }))

import { useTriviaPlay } from './useTriviaPlay'
import type { TriviaPlayProps } from '@js/types/trivia'

const NOW = 2_000_000

function props(over: Partial<TriviaPlayProps> = {}): TriviaPlayProps {
  return {
    room: { id: 'r1', code: 'ABC', title: 'Sala', potAmount: 0, currentPlayers: 3, maxPlayers: 10 },
    game: { id: 'g1', currentQuestion: 1, totalQuestions: 5, isPaused: false },
    question: {
      id: 'q1', text: '¿?', options: ['a', 'b', 'c', 'd'], correctOptionIndex: 0, timeLimit: 20, points: 100,
      startedAtMs: NOW, deadlineMs: NOW + 20_000
    },
    myAnswer: null, reveal: null, score: 0, serverNowMs: NOW + 2_000,
    player: { id: 'p1', name: 'Ana' }, powerUps: null, isHost: false, ...over
  } as TriviaPlayProps
}

async function mountGame(p: TriviaPlayProps = props()) {
  const game = useTriviaPlay(p)
  await Promise.all(mounted.map((fn) => fn()))
  return game
}

const accepted = { ok: true, status: 200, data: { success: true } }

describe('useTriviaPlay', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.setSystemTime(NOW + 2_000)
    vi.spyOn(Math, 'random').mockReturnValue(0.5)
    stateListeners.length = 0
    connection.state = 'connected'
    unmounted.forEach((fn) => fn())
    mounted.length = 0
    unmounted.length = 0
    Object.keys(handlers).forEach((k) => delete handlers[k])
    Object.values(api).forEach((m) => m.mockReset())
    reload.mockReset()
  })

  it('guarda cuántos llevan respondida la pregunta cuando el servidor lo informa, y lo limpia con la siguiente', async () => {
    api.submitAnswer.mockResolvedValueOnce({ ok: true, status: 200, data: { success: true, answered_count: 3, players: 8 } })
    const g = await mountGame()

    g.selectAnswer(1)
    await vi.advanceTimersByTimeAsync(0)

    expect(g.answeredProgress.value).toEqual({ answered: 3, players: 8 })
  })

  it('sin contador en la respuesta no inventa un avance', async () => {
    api.submitAnswer.mockResolvedValueOnce(accepted)
    const g = await mountGame()

    g.selectAnswer(1)
    await vi.advanceTimersByTimeAsync(0)

    expect(g.answeredProgress.value).toBeNull()
  })

  it('reintenta el envío ante un fallo de red y la respuesta llega', async () => {
    api.submitAnswer.mockRejectedValueOnce(new Error('offline')).mockResolvedValueOnce(accepted)
    const g = await mountGame()

    g.selectAnswer(1)
    await vi.advanceTimersByTimeAsync(0)
    expect(api.submitAnswer).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(1_300)

    expect(api.submitAnswer).toHaveBeenCalledTimes(2)
    expect(g.answerFailed.value).toBe(false)
    expect(g.status.value).toBe('answered')
  })

  it('un rechazo definitivo del servidor (409) no se reintenta', async () => {
    api.submitAnswer.mockResolvedValue({ ok: false, status: 409, data: { success: false } })
    const g = await mountGame()

    g.selectAnswer(1)
    await vi.advanceTimersByTimeAsync(10_000)

    expect(api.submitAnswer).toHaveBeenCalledTimes(1)
    expect(g.answerFailed.value).toBe(false)
  })

  it('si se agotan los reintentos con la pregunta abierta, avisa y deja volver a tocar', async () => {
    api.submitAnswer.mockRejectedValue(new Error('offline'))
    const g = await mountGame()

    g.selectAnswer(2)
    await vi.advanceTimersByTimeAsync(6_000)

    expect(api.submitAnswer).toHaveBeenCalledTimes(4)
    expect(g.answerFailed.value).toBe(true)
    expect(g.status.value).toBe('playing')
    expect(g.canAnswer.value).toBe(true)
  })

  it('al vencer sin responder, la respuesta "sin contestar" sale con un desfase aleatorio', async () => {
    api.submitAnswer.mockResolvedValue(accepted)
    const g = await mountGame()

    await vi.advanceTimersByTimeAsync(18_100) // pasa el vencimiento (NOW + 20 s)
    expect(g.status.value).toBe('answered')
    expect(api.submitAnswer).not.toHaveBeenCalled() // todavía dentro del desfase (random 0,5 × 500 ms)
    await vi.advanceTimersByTimeAsync(300)

    expect(api.submitAnswer).toHaveBeenCalledTimes(1)
    expect(api.submitAnswer.mock.calls[0][2]).toBe(-1)
  })

  it('al cerrarse la pregunta pide su resultado por HTTP y actualiza el puntaje', async () => {
    api.getMyResult.mockResolvedValue({
      ok: true, status: 200,
      data: { success: true, answered: true, is_correct: true, points_earned: 120, correct_option_index: 1, current_score: 120, question_id: 'q1' }
    })
    const g = await mountGame()

    handlers['.trivia.question.closed']({
      question_id: 'q1', correct_option_index: 1, distribution: [0, 1, 0, 0], answered_count: 1, player_count: 3,
      next_question_at_ms: NOW + 10_000, server_timestamp: NOW + 2_000, is_last_question: false
    })
    expect(g.status.value).toBe('reveal')
    await vi.advanceTimersByTimeAsync(1_300) // desfase aleatorio de hasta 1,2 s

    expect(api.getMyResult).toHaveBeenCalledWith('g1', 'q1')
    expect(g.score.value).toBe(120)
  })

  it('reintenta el resultado si el primer intento falla', async () => {
    api.getMyResult.mockRejectedValueOnce(new Error('offline')).mockResolvedValueOnce({
      ok: true, status: 200,
      data: { success: true, answered: false, is_correct: false, points_earned: 0, correct_option_index: 1, current_score: 40, question_id: 'q1' }
    })
    const g = await mountGame()

    handlers['.trivia.question.closed']({
      question_id: 'q1', correct_option_index: 1, distribution: [0, 0, 0, 0], answered_count: 0, player_count: 3,
      next_question_at_ms: NOW + 10_000, server_timestamp: NOW + 2_000, is_last_question: false
    })
    await vi.advanceTimersByTimeAsync(3_000)

    expect(api.getMyResult).toHaveBeenCalledTimes(2)
    expect(g.score.value).toBe(40)
  })

  it('avisa cuando el socket se cae tras haber estado conectado y recarga al volver', async () => {
    const g = await mountGame()
    expect(g.connected.value).toBe(true)

    stateListeners.forEach((fn) => fn({ current: 'unavailable' }))
    expect(g.connected.value).toBe(false)

    stateListeners.forEach((fn) => fn({ current: 'connected' }))
    expect(g.connected.value).toBe(true)
    await vi.advanceTimersByTimeAsync(1_100)
    expect(reload).toHaveBeenCalledTimes(1)
  })

  it('no avisa de desconexión mientras hace la conexión inicial', async () => {
    connection.state = 'connecting'
    const g = await mountGame()

    stateListeners.forEach((fn) => fn({ current: 'connecting' }))

    expect(g.connected.value).toBe(true)
  })

  it('la recarga de estado lleva un desfase aleatorio (no recargan todos a la vez)', async () => {
    await mountGame(props({ question: null, serverNowMs: NOW }))
    await vi.advanceTimersByTimeAsync(15_500) // sala sin pregunta: tras 15 s sin avances se pide resincronizar…
    expect(reload).not.toHaveBeenCalled() // …pero la recarga espera su desfase (0,5 × 2,5 s)
    await vi.advanceTimersByTimeAsync(2_000)

    expect(reload).toHaveBeenCalledTimes(1)
  })
})
