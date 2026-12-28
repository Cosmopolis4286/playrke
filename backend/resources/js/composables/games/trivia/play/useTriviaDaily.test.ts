import { describe, expect, it, vi, beforeEach, afterEach } from 'vitest'
import { effectScope, nextTick } from 'vue'

const api = vi.hoisted(() => ({ postJson: vi.fn() }))
vi.mock('./triviaPlayApi', () => api)
vi.mock('@inertiajs/vue3', () => ({ router: { reload: vi.fn() } }))
vi.mock('@js/routes/triviaRoutes', () => ({ getRoute: (name: string) => `/${name}` }))

import { useTriviaDaily, type DailyState, type SoloInitial } from './useTriviaDaily'

const question = (over = {}) => ({ id: 'q1', index: 1, total: 3, text: '¿?', image: null, options: ['A', 'B'], deadline_ms: Date.now() + 15_000, seconds_left: 15, server_now_ms: Date.now(), ...over })
const run2 = (state: SoloInitial) => effectScope().run(() => useTriviaDaily(state, { begin: 'practiceBegin', answer: 'practiceAnswer' }))!
const run = (state: DailyState) => effectScope().run(() => useTriviaDaily(state))!

describe('useTriviaDaily', () => {
  beforeEach(() => { vi.useFakeTimers(); api.postJson.mockReset() })
  afterEach(() => vi.useRealTimers())

  it('arranca en la fase que dice el servidor', () => {
    expect(run({ available: false }).phase.value).toBe('unavailable')
    expect(run({ available: true, status: 'new' }).phase.value).toBe('ready')
    expect(run({ available: true, status: 'finished' }).phase.value).toBe('finished')
    expect(run({ available: true, status: 'playing', question: question() }).phase.value).toBe('playing')
  })

  it('empieza, responde y muestra el resultado con la respuesta correcta', async () => {
    const daily = run({ available: true, status: 'new' })
    api.postJson.mockResolvedValueOnce({ ok: true, status: 200, data: { success: true, question: question() } })
    await daily.begin()
    expect(daily.phase.value).toBe('playing')
    expect(daily.timeLeft.value).toBe(15)

    api.postJson.mockResolvedValueOnce({ ok: true, status: 200, data: { success: true, is_correct: true, correct_option_index: 1, points: 1400, finished: false, explanation: 'Porque sí', timed_out: false, question_id: 'q1', score: 1400 } })
    await daily.answer(1)
    await nextTick()

    expect(api.postJson).toHaveBeenLastCalledWith('/dailyAnswer', { question_id: 'q1', selected_option_index: 1 })
    expect(daily.phase.value).toBe('result')
    expect(daily.result.value?.correct_option_index).toBe(1)
  })

  it('la práctica habla con sus propias rutas y conserva lo que hicieron los bots', async () => {
    const practice = run2({ available: true, status: 'none' })
    api.postJson.mockResolvedValueOnce({ ok: true, status: 200, data: { success: true, question: question() } })
    await practice.begin()
    expect(api.postJson).toHaveBeenLastCalledWith('/practiceBegin')

    const bots = [{ name: 'Bot Lía', is_correct: true, points: 1300, time_ms: 4000 }]
    api.postJson.mockResolvedValueOnce({ ok: true, status: 200, data: { success: true, is_correct: false, correct_option_index: 1, points: 0, finished: false, explanation: null, timed_out: false, question_id: 'q1', score: 0, bots, standings: [{ name: 'Bot Lía', score: 1300, is_you: false }] } })
    await practice.answer(0)

    expect(api.postJson).toHaveBeenLastCalledWith('/practiceAnswer', { question_id: 'q1', selected_option_index: 0 })
    expect(practice.result.value?.bots).toEqual(bots)
  })

  it('un fallo de red permite reintentar sin perder la pregunta', async () => {
    const daily = run({ available: true, status: 'playing', question: question() })
    api.postJson.mockRejectedValueOnce(new Error('offline'))
    await daily.answer(0)

    expect(daily.failed.value).toBe(true)
    expect(daily.phase.value).toBe('playing')
    expect(daily.busy.value).toBe(false)
  })

  it('el tiempo restante usa el reloj del servidor, no el del dispositivo', () => {
    const skewed = question({ server_now_ms: Date.now() + 60_000, deadline_ms: Date.now() + 60_000 + 10_000 })
    expect(run({ available: true, status: 'playing', question: skewed }).timeLeft.value).toBe(10)
  })
})
