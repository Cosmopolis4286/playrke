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

import { applyLobbyEvent, useStopLobby, type LobbyView } from './useStopLobby'
import type { StopLobbyEvent, StopLobbyRoom } from '@js/types/stop'

function room(id: string, over: Partial<StopLobbyRoom> = {}): StopLobbyRoom {
  return { game_id: id, title: `Sala ${id}`, locale: 'es', host: 'ana', players: 1, max_players: 4, rounds: 3, round_seconds: 60, mine: false, ...over }
}

function view(rooms: StopLobbyRoom[], over: Partial<LobbyView['meta']> = {}): LobbyView {
  return { rooms, meta: { page: 1, per_page: 12, total: rooms.length, last_page: 1, ...over } }
}

function upsert(id: string, over: Partial<Omit<StopLobbyRoom, 'mine'>> = {}): StopLobbyEvent {
  const { mine: _mine, ...base } = room(id, over)
  return { action: 'upsert', game_id: id, room: base, server_timestamp: 1 }
}

const remove = (id: string): StopLobbyEvent => ({ action: 'remove', game_id: id, room: null, server_timestamp: 1 })

describe('applyLobbyEvent', () => {
  it('en la primera página sin filtros añade la sala nueva arriba (ids más nuevos primero, aunque no quepan en un number)', () => {
    const next = applyLobbyEvent(view([room('900000000000000002'), room('900000000000000001')]), upsert('900000000000000003'), true)

    expect(next.rooms.map((r) => r.game_id)).toEqual(['900000000000000003', '900000000000000002', '900000000000000001'])
    expect(next.meta.total).toBe(3)
  })

  it('con búsqueda, idioma o página > 1 no mete salas nuevas: no sabe si encajan ni dónde caerían', () => {
    const current = view([room('1')], { total: 30, last_page: 3, page: 2 })

    expect(applyLobbyEvent(current, upsert('2'), false)).toBe(current)
  })

  it('actualiza en su sitio una sala que ya se ve, con o sin filtros, y conserva si es mía', () => {
    const current = view([room('20', { mine: true, players: 1 }), room('10')])

    for (const unfiltered of [true, false]) {
      const next = applyLobbyEvent(current, upsert('20', { players: 3 }), unfiltered)
      expect(next.rooms).toHaveLength(2)
      expect(next.rooms[0]).toMatchObject({ game_id: '20', players: 3, mine: true })
      expect(next.meta.total).toBe(2)
    }
  })

  it('quita la sala que empieza o se cancela y baja el total; si no estaba visible no cambia nada', () => {
    const current = view([room('2'), room('1')], { total: 9 })

    const next = applyLobbyEvent(current, remove('2'), false)
    expect(next.rooms.map((r) => r.game_id)).toEqual(['1'])
    expect(next.meta.total).toBe(8)
    expect(applyLobbyEvent(current, remove('99'), false)).toBe(current)
  })

  it('oculta la sala que se llena salvo a quien ya está dentro, y no ofrece una nueva ya llena', () => {
    expect(applyLobbyEvent(view([room('5', { players: 3 })]), upsert('5', { players: 4 }), true).rooms).toEqual([])
    expect(applyLobbyEvent(view([room('5', { players: 3, mine: true })]), upsert('5', { players: 4 }), true).rooms).toHaveLength(1)
    expect(applyLobbyEvent(view([]), upsert('6', { players: 4 }), true).rooms).toEqual([])
  })

  it('respeta las salas por página y amplía las páginas totales cuando hace falta', () => {
    const rooms = Array.from({ length: 12 }, (_, i) => room(String(100 + i)))

    const next = applyLobbyEvent(view(rooms), upsert('500'), true)

    expect(next.rooms).toHaveLength(12)
    expect(next.rooms[0].game_id).toBe('500')
    expect(next.rooms.some((r) => r.game_id === '100')).toBe(false)
    expect(next.meta).toMatchObject({ total: 13, last_page: 2 })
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
    const current = ref<LobbyView>(view([room('1')]))
    const refresh = vi.fn(async () => undefined)
    let unfiltered = true
    useStopLobby(current, () => unfiltered, refresh)
    mounted.forEach((fn) => fn())

    expect(privateChannel).toHaveBeenCalledWith('stop.lobby')
    handlers['.stop.lobby.changed'](upsert('2'))
    handlers['.stop.lobby.changed'](remove('1'))
    expect(current.value.rooms.map((r) => r.game_id)).toEqual(['2'])

    // Con una búsqueda activa, una sala nueva no se mete en los resultados.
    unfiltered = false
    handlers['.stop.lobby.changed'](upsert('3'))
    expect(current.value.rooms.map((r) => r.game_id)).toEqual(['2'])
    expect(refresh).not.toHaveBeenCalled()
  })

  it('sondea cada 10 s hasta confirmar el canal y cada 30 s después, resincronizando al suscribirse', () => {
    const refresh = vi.fn(async () => undefined)
    useStopLobby(ref<LobbyView>(view([])), () => true, refresh)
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
    useStopLobby(ref<LobbyView>(view([])), () => true, refresh)
    mounted.forEach((fn) => fn())

    unmounted.forEach((fn) => fn())
    vi.advanceTimersByTime(60_000)

    expect(leave).toHaveBeenCalledWith('stop.lobby')
    expect(refresh).not.toHaveBeenCalled()
  })
})
