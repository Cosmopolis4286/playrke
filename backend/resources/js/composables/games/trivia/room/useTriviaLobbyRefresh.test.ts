import { beforeEach, describe, expect, it, vi } from 'vitest'

const mounted: Array<() => unknown> = []
const unmounted: Array<() => unknown> = []
vi.mock('vue', async (orig) => ({
  ...(await orig<typeof import('vue')>()),
  onMounted: (fn: () => unknown) => { mounted.push(fn) },
  onUnmounted: (fn: () => unknown) => { unmounted.push(fn) }
}))

const reload = vi.fn()
vi.mock('@inertiajs/vue3', () => ({ router: { reload: (opts: { only: string[], onFinish: () => void }) => reload(opts) } }))

import { useTriviaLobbyRefresh } from './useTriviaLobbyRefresh'

function visibility(state: 'visible' | 'hidden') {
  Object.defineProperty(document, 'visibilityState', { value: state, configurable: true })
}

describe('useTriviaLobbyRefresh', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    unmounted.splice(0).forEach((fn) => fn())
    mounted.length = 0
    reload.mockReset()
    visibility('visible')
  })

  it('pide solo las salas y los conteos, cada 25 s', async () => {
    useTriviaLobbyRefresh()
    mounted.forEach((fn) => fn())

    await vi.advanceTimersByTimeAsync(25_500)

    expect(reload).toHaveBeenCalledTimes(1)
    expect(reload.mock.calls[0][0].only).toEqual(['rooms', 'stats'])
  })

  it('no apila peticiones mientras la anterior no termina', async () => {
    useTriviaLobbyRefresh()
    mounted.forEach((fn) => fn())

    await vi.advanceTimersByTimeAsync(80_000)

    expect(reload).toHaveBeenCalledTimes(1) // nunca llamó onFinish
    reload.mock.calls[0][0].onFinish()
    await vi.advanceTimersByTimeAsync(25_500)
    expect(reload).toHaveBeenCalledTimes(2)
  })

  it('con la pestaña oculta no consulta y al volver refresca enseguida', async () => {
    useTriviaLobbyRefresh()
    mounted.forEach((fn) => fn())

    visibility('hidden')
    await vi.advanceTimersByTimeAsync(60_000)
    expect(reload).not.toHaveBeenCalled()

    visibility('visible')
    document.dispatchEvent(new Event('visibilitychange'))
    expect(reload).toHaveBeenCalledTimes(1)
  })

  it('al salir de la página deja de consultar', async () => {
    useTriviaLobbyRefresh()
    mounted.forEach((fn) => fn())
    unmounted.forEach((fn) => fn())

    await vi.advanceTimersByTimeAsync(60_000)

    expect(reload).not.toHaveBeenCalled()
  })
})
