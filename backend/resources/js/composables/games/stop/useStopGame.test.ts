import { beforeEach, describe, expect, it, vi } from 'vitest'

// Ciclo de vida de Vue: se capturan los hooks para dispararlos a mano.
const mounted: Array<() => unknown> = []
const unmounted: Array<() => unknown> = []
vi.mock('vue', async (orig) => ({
  ...(await orig<typeof import('vue')>()),
  onMounted: (fn: () => unknown) => { mounted.push(fn) },
  onUnmounted: (fn: () => unknown) => { unmounted.push(fn) }
}))

// Echo falso: guarda los listeners por evento para emitirlos desde la prueba.
const handlers: Record<string, (payload: unknown) => void> = {}
const leave = vi.fn()
let onSubscribed: (() => void) | null = null
const channel = {
  listen(event: string, fn: (payload: unknown) => void) { handlers[event] = fn; return channel },
  subscribed(fn: () => void) { onSubscribed = fn; return channel }
}
const privateChannel = vi.fn(() => channel)
// Conexión del socket (pusher-js): se guardan los oyentes de `state_change` para emitir cambios de estado a mano.
const stateListeners: Array<(s: { current: string }) => void> = []
const connection = {
  state: 'connected',
  bind: vi.fn((_event: string, fn: (s: { current: string }) => void) => { stateListeners.push(fn) }),
  unbind: vi.fn((_event: string, fn: (s: { current: string }) => void) => { stateListeners.splice(stateListeners.indexOf(fn), 1) })
}
vi.mock('@js/plugins/echo', () => ({ getEchoInstance: () => ({ private: privateChannel, leave, connector: { pusher: { connection } } }) }))

const api = vi.hoisted(() => ({
  show: vi.fn(), answer: vi.fn(), stop: vi.fn(), start: vi.fn(), vote: vi.fn(), reportAnswer: vi.fn(), kick: vi.fn()
}))
vi.mock('./stopApi', () => ({ stopApi: api }))

import { useStopGame } from './useStopGame'
import { stopText } from './stopText'
import type { StopRound, StopSnapshot } from '@js/types/stop'

const NOW = 1_000_000

function round(over: Partial<StopRound> = {}): StopRound {
  return {
    id: 'r1', number: 1, letter: 'A', status: 'open',
    categories: [{ id: 'c1', name: 'Animal', name_es: null }, { id: 'c2', name: 'Color', name_es: null }],
    started_at_ms: NOW, stop_allowed_at_ms: NOW + 8_000, ends_at_ms: NOW + 60_000, grace_ends_at_ms: null, ...over
  }
}

function snapshot(over: Partial<StopSnapshot> = {}): StopSnapshot {
  return {
    room: null,
    game: { id: 'g1', status: 'playing', current_round: 1 },
    standings: [{ user_id: 'u1', name: 'Ana', total_score: 0, position: null }],
    server_now_ms: NOW + 5_000, round: round(), my_answers: { c1: 'ant' }, my_votes: {}, reveal: null, ...over
  }
}

async function mountGame(myUserId = '') {
  const game = useStopGame('g1', stopText('es'), myUserId)
  await Promise.all(mounted.map((fn) => fn()))
  return game
}

describe('useStopGame', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.setSystemTime(NOW + 5_000) // el reloj local coincide con el del servidor en el snapshot
    stateListeners.length = 0
    connection.state = 'connected'
    unmounted.forEach((fn) => fn()) // desmonta los juegos de la prueba anterior: quita sus oyentes del documento
    mounted.length = 0
    unmounted.length = 0
    Object.keys(handlers).forEach((k) => delete handlers[k])
    onSubscribed = null
    Object.values(api).forEach((m) => m.mockReset())
    leave.mockReset()
    privateChannel.mockClear()
    api.show.mockResolvedValue({ ok: true, status: 200, data: snapshot() })
    api.answer.mockResolvedValue({ ok: true, status: 200, data: { success: true } })
    api.stop.mockResolvedValue({ ok: true, status: 200, data: { success: true } })
  })

  it('carga el estado al montar y escucha el canal privado de la partida', async () => {
    const g = await mountGame()

    expect(api.show).toHaveBeenCalledWith('g1')
    expect(privateChannel).toHaveBeenCalledWith('stop.game.g1')
    expect(g.status.value).toBe('playing')
    expect(g.round.value?.letter).toBe('A')
    expect(g.answers.value).toEqual({ c1: 'ant' })
    expect(g.loading.value).toBe(false)
  })

  it('muestra el mensaje del servidor si no puede cargar la partida', async () => {
    api.show.mockResolvedValue({ ok: false, status: 403, data: { message: 'No participas en esta partida.' } })
    const g = await mountGame()

    expect(g.error.value).toBe('No participas en esta partida.')
    expect(g.loading.value).toBe(false)
  })

  it('usa el texto de respaldo en el idioma de la interfaz si el servidor no manda mensaje', async () => {
    api.show.mockResolvedValue({ ok: false, status: 500, data: {} })
    const game = useStopGame('g1', stopText('en'))
    await Promise.all(mounted.map((fn) => fn()))

    expect(game.error.value).toBe('Could not load the game.')
  })

  it('guarda cada respuesta 400 ms después de dejar de escribir, una sola vez con el último texto', async () => {
    const g = await mountGame()

    g.setAnswer('c2', 'r')
    g.setAnswer('c2', 'ro')
    g.setAnswer('c2', 'rojo')
    await vi.advanceTimersByTimeAsync(399)
    expect(api.answer).not.toHaveBeenCalled()

    await vi.advanceTimersByTimeAsync(2)
    expect(api.answer).toHaveBeenCalledTimes(1)
    expect(api.answer).toHaveBeenCalledWith('r1', 'c2', 'rojo')
    expect(g.answers.value.c2).toBe('rojo')
  })

  it('indica cuándo se puede escribir y cuándo se puede pulsar STOP', async () => {
    vi.setSystemTime(NOW - 2_000)
    api.show.mockResolvedValue({ ok: true, status: 200, data: snapshot({ server_now_ms: NOW - 2_000 }) })
    const g = await mountGame()
    expect(g.countdown.value).toBe(2)
    expect(g.writing.value).toBe(false)

    await vi.advanceTimersByTimeAsync(2_500)
    expect(g.countdown.value).toBe(0)
    expect(g.writing.value).toBe(true)
    expect(g.allFilled.value).toBe(false) // falta c2

    g.setAnswer('c2', 'rojo')
    expect(g.allFilled.value).toBe(true)
  })

  it('envía las respuestas pendientes antes de ¡STOP!', async () => {
    const g = await mountGame()
    const order: string[] = []
    api.answer.mockImplementation(async () => { order.push('answer'); return { ok: true, status: 200, data: { success: true } } })
    api.stop.mockImplementation(async () => { order.push('stop'); return { ok: true, status: 200, data: { success: true } } })

    g.setAnswer('c2', 'rojo')
    await g.pressStop()

    expect(order).toEqual(['answer', 'stop'])
    expect(api.answer).toHaveBeenCalledWith('r1', 'c2', 'rojo')
    expect(g.stopping.value).toBe(false)
  })

  it('muestra el error si otro jugador ya pulsó STOP', async () => {
    api.stop.mockResolvedValue({ ok: false, status: 409, data: { message: 'Otro jugador ya pulsó ¡STOP! en esta ronda.' } })
    const g = await mountGame()

    await g.pressStop()

    expect(g.error.value).toBe('Otro jugador ya pulsó ¡STOP! en esta ronda.')
    expect(g.stopping.value).toBe(false)
  })

  it('una ronda nueva por websocket limpia respuestas y revisión', async () => {
    const g = await mountGame()
    g.setAnswer('c2', 'rojo')

    handlers['.stop.round.started']({ round: round({ id: 'r2', number: 2, letter: 'B' }), server_timestamp: NOW + 70_000 })

    expect(g.round.value?.id).toBe('r2')
    expect(g.answers.value).toEqual({})
    expect(g.reveal.value).toBeNull()
  })

  it('¡STOP! mueve el plazo al margen de gracia y el cierre muestra la revisión', async () => {
    const g = await mountGame()

    handlers['.stop.stop.pressed']({ grace_ends_at_ms: NOW + 20_000, server_timestamp: NOW + 15_000 })
    expect(g.round.value?.status).toBe('stopped')
    expect(g.round.value?.grace_ends_at_ms).toBe(NOW + 20_000)

    const reveal = { round: round({ status: 'closed' }), stopper_id: 'u1', stop_adjustment: 25, round_totals: { u1: 250 }, standings: [], answers: [] }
    handlers['.stop.round.closed']({ ...reveal, server_timestamp: NOW + 22_000 })
    expect(g.round.value?.status).toBe('closed')
    expect(g.reveal.value?.round_totals.u1).toBe(250)
  })

  it('con el aviso liviano de cierre bloquea la ronda y pide la revisión por HTTP con desfase', async () => {
    const g = await mountGame()
    const reveal = { round: round({ status: 'closed' }), stopper_id: 'u1', stop_adjustment: 25, round_totals: { u1: 250 }, standings: [], answers: [] }
    api.show.mockResolvedValue({ ok: true, status: 200, data: snapshot({ round: round({ status: 'closed' }), reveal }) })
    vi.spyOn(Math, 'random').mockReturnValue(0.5)
    api.show.mockClear()

    handlers['.stop.round.closed']({ round_id: 'r1', number: 1, server_timestamp: NOW + 22_000 })

    expect(g.round.value?.status).toBe('closed')
    expect(g.reveal.value).toBeNull()
    expect(api.show).not.toHaveBeenCalled()
    await vi.advanceTimersByTimeAsync(800) // 0.5 × 1500 ms de desfase
    expect(api.show).toHaveBeenCalledTimes(1)
    expect(g.reveal.value?.round_totals.u1).toBe(250)
    vi.restoreAllMocks()
  })

  it('el aviso liviano de fin de partida pide el ranking final por HTTP', async () => {
    const g = await mountGame()
    api.show.mockClear()
    api.show.mockResolvedValue({ ok: true, status: 200, data: snapshot({ game: { id: 'g1', status: 'finished', current_round: 3 }, standings: [{ user_id: 'u1', name: 'Ana', total_score: 450, position: 1 }] }) })

    handlers['.stop.game.finished']({ server_timestamp: NOW })
    expect(g.status.value).toBe('finished')
    await vi.advanceTimersByTimeAsync(1600)

    expect(g.standings.value[0].total_score).toBe(450)
  })

  it('al reconectar el canal resincroniza; la primera suscripción no repite la carga', async () => {
    await mountGame()
    api.show.mockClear()

    onSubscribed?.() // primera suscripción: ya se cargó al montar
    expect(api.show).not.toHaveBeenCalled()
    onSubscribed?.() // reconexión
    expect(api.show).toHaveBeenCalledTimes(1)
  })

  it('un resync no pisa lo que se está escribiendo y aún no se guardó', async () => {
    const g = await mountGame()

    g.setAnswer('c1', 'antílope') // el servidor aún tiene "ant"
    await g.refresh()
    expect(g.answers.value.c1).toBe('antílope')

    await vi.advanceTimersByTimeAsync(500) // se guarda
    await g.refresh()
    expect(g.answers.value.c1).toBe('ant') // ya no hay nada pendiente: manda el servidor
  })

  it('en la sala de espera el aviso de jugadores actualiza la lista sin consultar', async () => {
    api.show.mockResolvedValue({ ok: true, status: 200, data: snapshot({ game: { id: 'g1', status: 'waiting', current_round: 0 }, round: null, standings: [{ user_id: 'u1', name: 'Ana', total_score: 0, position: null }] }) })
    const g = await mountGame()
    api.show.mockClear()

    handlers['.stop.players.changed']({ players: [{ user_id: 'u1', name: 'Ana' }, { user_id: 'u2', name: 'Beto' }] })

    expect(g.standings.value.map((s) => s.name)).toEqual(['Ana', 'Beto'])
    expect(api.show).not.toHaveBeenCalled()
    await vi.advanceTimersByTimeAsync(5000) // ya no se consulta cada 4 s
    expect(api.show).not.toHaveBeenCalled()
    await vi.advanceTimersByTimeAsync(10_500)
    expect(api.show).toHaveBeenCalledTimes(1)
  })

  it('si cambia el anfitrión o alguien abandona la partida, se vuelve a pedir el estado', async () => {
    api.show.mockResolvedValue({ ok: true, status: 200, data: snapshot({ game: { id: 'g1', status: 'waiting', current_round: 0 }, round: null, standings: [{ user_id: 'u1', name: 'Ana', total_score: 0, position: null }] }) })
    const g = await mountGame()
    api.show.mockClear()

    handlers['.stop.players.changed']({ players: [{ user_id: 'u2', name: 'Beto' }], host_changed: true })

    expect(g.standings.value.map((s) => s.name)).toEqual(['Ana']) // no pinta la lista del aviso: pide el estado completo
    await vi.advanceTimersByTimeAsync(2000)
    expect(api.show).toHaveBeenCalledTimes(1)
  })

  it('el anfitrión expulsa a un jugador: sale de la lista; si falla, avisa y no toca la lista', async () => {
    const waiting = snapshot({ game: { id: 'g1', status: 'waiting', current_round: 0 }, round: null, standings: [{ user_id: 'u1', name: 'Ana', total_score: 0, position: null }, { user_id: 'u2', name: 'Beto', total_score: 0, position: null }] })
    api.show.mockResolvedValue({ ok: true, status: 200, data: waiting })
    const g = await mountGame('u1')

    api.kick.mockResolvedValueOnce({ ok: false, status: 409, data: { success: false, message: 'Ya empezó' } })
    await g.kick('u2')
    expect(g.error.value).toBe('Ya empezó')
    expect(g.standings.value).toHaveLength(2)

    api.kick.mockResolvedValueOnce({ ok: true, status: 200, data: { success: true } })
    await g.kick('u2')
    expect(api.kick).toHaveBeenLastCalledWith('g1', 'u2')
    expect(g.standings.value.map((s) => s.user_id)).toEqual(['u1'])
  })

  it('si me expulsan lo sé por el aviso y dejo de consultar el estado; si expulsan a otro no cambia nada', async () => {
    api.show.mockResolvedValue({ ok: true, status: 200, data: snapshot({ game: { id: 'g1', status: 'waiting', current_round: 0 }, round: null }) })
    const g = await mountGame('u1')

    handlers['.stop.player.removed']({ user_id: 'u9' })
    expect(g.removed.value).toBe(false)

    handlers['.stop.player.removed']({ user_id: 'u1' })
    expect(g.removed.value).toBe(true)
    api.show.mockClear()
    await g.refresh()
    expect(api.show).not.toHaveBeenCalled() // ya no participo: no se consulta (daría 404)
  })

  it('al terminar la partida guarda el XP y los logros que recibió; sin recompensa queda en null', async () => {
    api.show.mockResolvedValue({ ok: true, status: 200, data: snapshot({ game: { id: 'g1', status: 'finished', current_round: 1 }, my_rewards: { xp: 100, won: true, achievements: ['Campeón de Stop'] } }) })
    const g = await mountGame('u1')
    expect(g.rewards.value).toEqual({ xp: 100, won: true, achievements: ['Campeón de Stop'] })

    api.show.mockResolvedValue({ ok: true, status: 200, data: snapshot({ game: { id: 'g1', status: 'finished', current_round: 1 }, my_rewards: null }) })
    await g.refresh()
    expect(g.rewards.value).toBeNull()
  })

  it('reportar una respuesta la marca como reportada y el estado recupera las ya reportadas', async () => {
    api.show.mockResolvedValue({ ok: true, status: 200, data: snapshot({ my_reports: ['a1'] }) })
    api.reportAnswer.mockResolvedValue({ ok: true, status: 200, data: { success: true, hidden: false } })
    const g = await mountGame()
    expect(g.reported.value).toEqual({ a1: true })

    await g.reportAnswer('a2', 'spam')
    expect(api.reportAnswer).toHaveBeenCalledWith('a2', 'spam')
    expect(g.reported.value).toEqual({ a1: true, a2: true })

    api.reportAnswer.mockResolvedValue({ ok: false, status: 422, data: { message: 'no' } })
    await g.reportAnswer('a3', 'other')
    expect(g.reported.value.a3).toBeUndefined()
    expect(g.error.value).toBe('no')
  })

  it('si ¡STOP! falla por la red el botón se libera para reintentar', async () => {
    api.stop.mockRejectedValue(new Error('network'))
    const g = await mountGame()

    await expect(g.pressStop()).rejects.toThrow('network')
    expect(g.stopping.value).toBe(false)
  })

  it('un guardado fallido sigue pendiente, se reintenta y un resync no pisa el texto', async () => {
    api.answer.mockResolvedValueOnce({ ok: false, status: 0, data: { success: false } })
    const g = await mountGame()

    g.setAnswer('c2', 'rojo')
    await vi.advanceTimersByTimeAsync(401)
    expect(api.answer).toHaveBeenCalledTimes(1)

    await g.refresh() // el servidor aún no tiene "rojo": no debe borrarlo del campo
    expect(g.answers.value.c2).toBe('rojo')

    await vi.advanceTimersByTimeAsync(1600)
    expect(api.answer).toHaveBeenCalledTimes(2)
    expect(api.answer).toHaveBeenLastCalledWith('r1', 'c2', 'rojo')
  })

  it('un guardado fuera de plazo (409) no se reintenta', async () => {
    api.answer.mockResolvedValue({ ok: false, status: 409, data: { success: false } })
    const g = await mountGame()

    g.setAnswer('c2', 'rojo')
    await vi.advanceTimersByTimeAsync(401)
    await vi.advanceTimersByTimeAsync(10_000)

    expect(api.answer).toHaveBeenCalledTimes(1)
    expect(g.error.value).toBeNull()
  })

  it('en el último segundo guarda al instante y al perder el foco envía lo pendiente', async () => {
    api.show.mockResolvedValue({ ok: true, status: 200, data: snapshot({ round: round({ ends_at_ms: NOW + 5_800 }) }) })
    const g = await mountGame()

    // Quedan ~0,8 s: sin esperar los 400 ms de costumbre.
    g.setAnswer('c2', 'rojo')
    await vi.advanceTimersByTimeAsync(1)
    expect(api.answer).toHaveBeenCalledWith('r1', 'c2', 'rojo')
  })

  it('al perder el foco se envía lo pendiente sin esperar', async () => {
    const g = await mountGame()

    g.setAnswer('c2', 'rojo')
    g.flushPending()
    await vi.advanceTimersByTimeAsync(1)

    expect(api.answer).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(500)
    expect(api.answer).toHaveBeenCalledTimes(1) // el temporizador de 400 ms ya no repite el envío
  })

  it('un fallo de red en el resync no lo apaga: sigue consultando', async () => {
    const g = await mountGame()
    api.show.mockResolvedValueOnce({ ok: false, status: 0, data: { success: false } })

    await vi.advanceTimersByTimeAsync(16_000)
    expect(api.show.mock.calls.length).toBeGreaterThanOrEqual(2)
    expect(g.error.value).toBe('No se pudo cargar la partida.')

    await vi.advanceTimersByTimeAsync(16_000)
    expect(api.show.mock.calls.length).toBeGreaterThanOrEqual(3)
    expect(g.error.value).toBeNull() // al volver la conexión el aviso desaparece
  })

  it('al volver a la pestaña pide el estado al instante', async () => {
    await mountGame()
    const calls = api.show.mock.calls.length

    document.dispatchEvent(new Event('visibilitychange'))
    await vi.advanceTimersByTimeAsync(1)

    expect(api.show.mock.calls.length).toBe(calls + 1)
  })

  it('avisa cuando el socket se cae tras haber estado conectado y resincroniza al volver', async () => {
    const g = await mountGame()
    expect(g.connected.value).toBe(true)

    stateListeners.forEach((fn) => fn({ current: 'unavailable' }))
    expect(g.connected.value).toBe(false)

    const calls = api.show.mock.calls.length
    stateListeners.forEach((fn) => fn({ current: 'connected' }))
    await vi.advanceTimersByTimeAsync(1)
    expect(g.connected.value).toBe(true)
    expect(api.show.mock.calls.length).toBe(calls + 1)
  })

  it('no avisa de desconexión mientras hace la conexión inicial', async () => {
    connection.state = 'connecting'
    const g = await mountGame()

    stateListeners.forEach((fn) => fn({ current: 'connecting' }))

    expect(g.connected.value).toBe(true)
  })

  it('cuenta atrás de la revisión hasta next_round_at_ms', async () => {
    const reveal = { round: round({ status: 'closed' }), stopper_id: null, stop_adjustment: 0, round_totals: {}, standings: [], answers: [], next_round_at_ms: NOW + 5_000 + 9_000, is_last_round: true }
    api.show.mockResolvedValue({ ok: true, status: 200, data: snapshot({ round: round({ status: 'closed' }), reveal }) })
    const g = await mountGame()

    expect(g.nextIn.value).toBe(9)
    await vi.advanceTimersByTimeAsync(4_000)
    expect(g.nextIn.value).toBe(5)
    await vi.advanceTimersByTimeAsync(20_000)
    expect(g.nextIn.value).toBe(0)
  })

  it('la revancha llega por aviso y por el estado de la partida terminada', async () => {
    api.show.mockResolvedValue({ ok: true, status: 200, data: snapshot({ game: { id: 'g1', status: 'finished', current_round: 3, rematch_game_id: null } }) })
    const g = await mountGame()
    expect(g.rematchGameId.value).toBeNull()

    handlers['.stop.rematch.ready']({ rematch_game_id: 'g2' })
    expect(g.rematchGameId.value).toBe('g2')

    api.show.mockResolvedValue({ ok: true, status: 200, data: snapshot({ game: { id: 'g1', status: 'finished', current_round: 3, rematch_game_id: 'g3' } }) })
    await g.refresh()
    expect(g.rematchGameId.value).toBe('g3')
  })

  it('una partida cancelada por inactividad pasa a cancelada, no a terminada', async () => {
    const g = await mountGame()
    api.show.mockResolvedValue({ ok: true, status: 200, data: snapshot({ game: { id: 'g1', status: 'cancelled', current_round: 2 } }) })

    handlers['.stop.game.finished']({ status: 'cancelled', server_timestamp: NOW })

    expect(g.status.value).toBe('cancelled')
  })

  it('al terminar la partida muestra el ranking final', async () => {
    const g = await mountGame()

    handlers['.stop.game.finished']({ standings: [{ user_id: 'u1', name: 'Ana', total_score: 300, position: 1 }] })

    expect(g.status.value).toBe('finished')
    expect(g.standings.value[0].total_score).toBe(300)
  })

  it('registra el voto propio al votar y muestra el error si falla', async () => {
    const g = await mountGame()

    api.vote.mockResolvedValueOnce({ ok: true, status: 200, data: { success: true } })
    await g.vote('w1', 'approve')
    expect(g.myVotes.value).toEqual({ w1: 'approve' })

    api.vote.mockResolvedValueOnce({ ok: false, status: 403, data: { message: 'Tu cuenta es demasiado nueva para votar palabras. Inténtalo más adelante.' } })
    await g.vote('w2', 'reject')
    expect(g.myVotes.value).toEqual({ w1: 'approve' })
    expect(g.error.value).toContain('demasiado nueva')
  })

  it('se resincroniza cada 15 s y al desmontar cierra el canal y cancela los guardados pendientes', async () => {
    const g = await mountGame()
    expect(api.show).toHaveBeenCalledTimes(1)

    await vi.advanceTimersByTimeAsync(15_000)
    expect(api.show).toHaveBeenCalledTimes(2)

    g.setAnswer('c2', 'rojo')
    await Promise.all(unmounted.map((fn) => fn()))
    expect(leave).toHaveBeenCalledWith('stop.game.g1')

    await vi.advanceTimersByTimeAsync(30_000)
    expect(api.answer).not.toHaveBeenCalled()
    expect(api.show).toHaveBeenCalledTimes(2)
  })

  it('habilita ¡STOP! solo pasado el tiempo mínimo desde el arranque', async () => {
    const game = await mountGame()
    expect(game.stopReady.value).toBe(false) // a los 5 s de ronda, mínimo 8 s

    vi.setSystemTime(NOW + 8_500)
    vi.advanceTimersByTime(500)
    expect(game.stopReady.value).toBe(true)
  })

  it('en la sala de espera resincroniza cada 15 s, y en juego antes si el vencimiento de la ronda está cerca', async () => {
    api.show.mockResolvedValue({ ok: true, status: 200, data: snapshot({ game: { id: 'g1', status: 'waiting', current_round: 0 }, round: null }) })
    await mountGame()
    api.show.mockClear()

    await vi.advanceTimersByTimeAsync(14_000)
    expect(api.show).not.toHaveBeenCalled()
    await vi.advanceTimersByTimeAsync(1_100)
    expect(api.show).toHaveBeenCalledTimes(1)

    // En juego con la ronda a 6 s de vencer: la siguiente consulta cae justo después del vencimiento (6 s + 2,5 s), no a los 15 s.
    await vi.advanceTimersByTimeAsync(14_000)
    const at = Date.now() + 1_000 // cuando se dispare la consulta
    api.show.mockResolvedValue({ ok: true, status: 200, data: snapshot({ server_now_ms: at, round: round({ ends_at_ms: at + 6_000 }) }) })
    await vi.advanceTimersByTimeAsync(1_100) // esta consulta ya trae la partida en juego
    api.show.mockClear()
    await vi.advanceTimersByTimeAsync(9_000)
    expect(api.show).toHaveBeenCalledTimes(1)
  })

  it('un espectador se identifica por el snapshot y sigue recibiendo los avisos de la ronda', async () => {
    api.show.mockResolvedValue({ ok: true, status: 200, data: snapshot({ viewer: 'spectator', my_answers: {} }) })
    const g = await mountGame()

    expect(g.spectating.value).toBe(true)
    expect(g.viewer.value).toBe('spectator')
    expect(g.answers.value).toEqual({})

    // La ronda siguiente le llega por el mismo canal.
    handlers['.stop.round.started']({ round: round({ id: 'r2', number: 2, letter: 'B' }), server_timestamp: NOW + 70_000 })
    expect(g.round.value?.letter).toBe('B')
    expect(g.spectating.value).toBe(true)
  })

  it('sin `viewer` en el snapshot (servidor anterior) se trata como jugador', async () => {
    const g = await mountGame()

    expect(g.viewer.value).toBe('player')
    expect(g.spectating.value).toBe(false)
  })
})
