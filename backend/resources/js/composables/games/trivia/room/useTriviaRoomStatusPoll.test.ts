import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'

const unmounted: Array<() => unknown> = []
vi.mock('vue', async (orig) => ({
  ...(await orig<typeof import('vue')>()),
  onUnmounted: (fn: () => unknown) => { unmounted.push(fn) }
}))

const get = vi.hoisted(() => vi.fn())
vi.mock('@js/plugins/axios', () => ({ default: { get } }))

import { useTriviaRoomStatusPoll } from './useTriviaRoomStatusPoll'

function setup(status: 'connected' | 'disconnected' | 'reconnecting') {
  const connectionStatus = ref(status)
  const onPlaying = vi.fn()
  const onCancelled = vi.fn()
  useTriviaRoomStatusPoll({
    roomCode: 'ABC', enabled: ref(true), connectionStatus, onPlaying, onCancelled, intervalMs: 8_000, connectedIntervalMs: 30_000
  })
  return { connectionStatus, onPlaying, onCancelled }
}

describe('useTriviaRoomStatusPoll', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    get.mockReset()
    get.mockResolvedValue({ data: { status: 'waiting' } })
    unmounted.splice(0).forEach((fn) => fn())
  })

  it('con el tiempo real conectado consulta solo cada 30 s', async () => {
    setup('connected')
    await vi.advanceTimersByTimeAsync(0)
    expect(get).toHaveBeenCalledTimes(1) // la consulta inicial

    await vi.advanceTimersByTimeAsync(20_000)
    expect(get).toHaveBeenCalledTimes(1)

    await vi.advanceTimersByTimeAsync(10_500)
    expect(get).toHaveBeenCalledTimes(2)
  })

  it('con el tiempo real caído consulta cada 8 s', async () => {
    setup('disconnected')
    await vi.advanceTimersByTimeAsync(0)
    expect(get).toHaveBeenCalledTimes(1)

    await vi.advanceTimersByTimeAsync(8_500)
    expect(get).toHaveBeenCalledTimes(2)
    await vi.advanceTimersByTimeAsync(8_000)
    expect(get).toHaveBeenCalledTimes(3)
  })

  it('al empezar la partida avisa y deja de consultar', async () => {
    get.mockResolvedValue({ data: { status: 'playing', gameId: 'g9' } })
    const { onPlaying } = setup('disconnected')

    await vi.advanceTimersByTimeAsync(0)
    expect(onPlaying).toHaveBeenCalledWith('g9')

    const calls = get.mock.calls.length
    await vi.advanceTimersByTimeAsync(30_000)
    expect(get.mock.calls.length).toBe(calls)
  })

  it('al reconectar consulta de inmediato por si se perdió el evento de inicio', async () => {
    const { connectionStatus } = setup('disconnected')
    await vi.advanceTimersByTimeAsync(0)
    expect(get).toHaveBeenCalledTimes(1)

    connectionStatus.value = 'connected'
    await vi.advanceTimersByTimeAsync(0)
    expect(get).toHaveBeenCalledTimes(2)
  })
})
