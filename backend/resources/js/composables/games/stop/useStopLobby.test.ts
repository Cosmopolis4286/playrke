import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'

// Ciclo de vida de Vue: se capturan los hooks para dispararlos a mano.
const mounted: Array<() => unknown> = []
const unmounted: Array<() => unknown> = []
vi.mock('vue', async (orig) => ({
  ...(await orig<typeof import('vue')>()),
  onMounted: (fn: () => unknown) => { mounted.push(fn) },
  onUnmounted: (fn: () => unknown) => { unmounted.push(fn) }
}))

// Echo falso: guarda los listeners para emitirlos desde la prueba.
const handlers: Record<string, (payload: unknown) => void> = {}
let onSubscribed: (() => void) | null = null
const leave = vi.fn()
const channel = {
  subscribed(fn: () => void) { onSubscribed = fn; return channel },
  listen(event: string, fn: (payload: unknown) => void) { handlers[event] = fn; return channel }
}
const privateChannel = vi.fn(() => channel)
vi.mock('@js/plugins/echo', () => ({ getEchoInstance: () => ({ private: privateChannel, leave }) }))

import { applyLobbyEvent, useStopLobby } from './useStopLobby'
import type { StopLobbyEvent, StopLobbyRoom } from '@js/types/stop'

function room(id: string, over: Partial<StopLobbyRoom> = {}): StopLobbyRoom {
  return { game_id: id, title: `Sala ${id}`, locale: 'es', host: 'ana', players: 1, max_players: 4, rounds: 3, round_seconds: 60, mine: false, ...over }
}

function upsert(id: string, over: Partial<Omit<StopLobbyRoom, 'mine'>> = {}): StopLobbyEvent {
  const { mine: _mine, ...base } = room(id, over)
  return { action: 'upsert', game_id: id, room: base, server_timestamp: 1 }
}

const remove = (id: string): StopLobbyEvent => ({ action: 'remove', game_id: id, room: null, server_timestamp: 1 })

describe('applyLobbyEvent', () => {
  it('añade una sala nueva arriba (ids más nuevos primero, aunque no quepan en un number)', () => {
    const list = [room('900000000000000002'), room('900000000000000001')]

    const next = applyLobbyEvent(list, upsert('900000000000000003'))

    expect(next.map((r) => r.game_id)).toEqual(['900000000000000003', '900000000000000002', '900000000000000001'])
  })

  it('actualiza una sala existente sin duplicarla y conserva si es mía', () => {
    const list = [room('20', { mine: true, players: 1 }), room('10')]

    const next = applyLobbyEvent(list, upsert('20', { players: 3 }))

    expect(next).toHaveLength(2)
    expect(next[0]).toMatchObject({ game_id: '20', players: 3, mine: true })
  })

  it('quita una sala cuando empieza o se cancela', () => {
    expect(applyLobbyEvent([room('2'), room('1')], remove('2')).map((r) => r.game_id)).toEqual(['1'])
    expect(applyLobbyEvent([room('1')], remove('99'))).toHaveLength(1)
  })

  it('oculta la sala que se llena salvo a quien ya está dentro', () => {
    expect(applyLobbyEvent([room('5', { players: 3 })], upsert('5', { players: 4 }))).toEqual([])
    expect(applyLobbyEvent([room('5', { players: 3, mine: true })], upsert('5', { players: 4 }))).toHaveLength(1)
    // Una sala nueva ya llena tampoco se ofrece.
    expect(applyLobbyEvent([], upsert('6', { players: 4 }))).toEqual([])
  })

  it('respeta el máximo de salas', () => {
    const list = Array.from({ length: 30 }, (_, i) => room(String(100 + i)))

    const next = applyLobbyEvent(list, upsert('500'))

    expect(next).toHaveLength(30)
    expect(next[0].game_id).toBe('500')
    expect(next.some((r) => r.game_id === '100')).toBe(false)
  })
})

describe('useStopLobby', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    mounted.length = 0
    unmounted.length = 0
    onSubscribed = null
    for (const k of Object.keys(handlers)) delete handlers[k]
    privateChannel.mockClear()
    leave.mockClear()
  })
  afterEach(() => vi.useRealTimers())

  it('aplica los avisos en vivo sin consultar al servidor', () => {
    const rooms = ref<StopLobbyRoom[]>([room('1')])
    const refresh = vi.fn(async () => undefined)
    useStopLobby(rooms, refresh)
    mounted.forEach((fn) => fn())

    expect(privateChannel).toHaveBeenCalledWith('stop.lobby')
    handlers['.stop.lobby.changed'](upsert('2'))
    handlers['.stop.lobby.changed'](remove('1'))

    expect(rooms.value.map((r) => r.game_id)).toEqual(['2'])
    expect(refresh).not.toHaveBeenCalled()
  })

  it('sondea cada 10 s hasta confirmar el canal y cada 30 s después, resincronizando al suscribirse', () => {
    const refresh = vi.fn(async () => undefined)
    useStopLobby(ref<StopLobbyRoom[]>([]), refresh)
    mounted.forEach((fn) => fn())

    vi.advanceTimersByTime(10_000)
    expect(refresh).toHaveBeenCalledTimes(1)

    onSubscribed?.() // canal confirmado: consulta inmediata y pasa al sondeo lento
    expect(refresh).toHaveBeenCalledTimes(2)
    vi.advanceTimersByTime(10_000)
    expect(refresh).toHaveBeenCalledTimes(2)
    vi.advanceTimersByTime(20_000)
    expect(refresh).toHaveBeenCalledTimes(3)
  })

  it('al salir deja el canal y detiene el sondeo', () => {
    const refresh = vi.fn(async () => undefined)
    useStopLobby(ref<StopLobbyRoom[]>([]), refresh)
    mounted.forEach((fn) => fn())

    unmounted.forEach((fn) => fn())
    vi.advanceTimersByTime(60_000)

    expect(leave).toHaveBeenCalledWith('stop.lobby')
    expect(refresh).not.toHaveBeenCalled()
  })
})
