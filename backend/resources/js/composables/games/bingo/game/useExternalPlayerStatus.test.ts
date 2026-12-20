import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { ref } from 'vue'

const get = vi.fn()
vi.mock('@/js/plugins/axios', () => ({ default: { get: (...a: unknown[]) => get(...a) } }))

import { useExternalPlayerStatus } from './useExternalPlayerStatus'

const base = { pending_cards: 0, rejected_cards: 0, prizes: [], sold_by: null, commerce_name: null }

describe('useExternalPlayerStatus', () => {
  beforeEach(() => { vi.useFakeTimers(); get.mockReset() })
  afterEach(() => { vi.useRealTimers() })

  it('arranca con el estado inicial y lo reemplaza al consultar', async () => {
    get.mockResolvedValue({ data: { success: true, data: { ...base, pending_cards: 2 } } })
    const s = useExternalPlayerStatus({ apiBase: ref('/bingo/external/abc'), initial: base })

    expect(s.status.value?.pending_cards).toBe(0)
    await s.refresh()

    expect(get).toHaveBeenCalledWith('/bingo/external/abc/status')
    expect(s.status.value?.pending_cards).toBe(2)
  })

  it('conserva el último estado si la consulta falla', async () => {
    get.mockRejectedValue(new Error('red'))
    const s = useExternalPlayerStatus({ apiBase: ref('/x'), initial: { ...base, rejected_cards: 1 } })

    await s.refresh()

    expect(s.status.value?.rejected_cards).toBe(1)
  })

  it('consulta cada intervalo y deja de hacerlo al detenerse', async () => {
    get.mockResolvedValue({ data: { success: true, data: base } })
    const s = useExternalPlayerStatus({ apiBase: ref('/x'), initial: base, intervalMs: 1000 })

    s.start()
    await vi.advanceTimersByTimeAsync(3000)
    expect(get).toHaveBeenCalledTimes(3)

    s.stop()
    await vi.advanceTimersByTimeAsync(3000)
    expect(get).toHaveBeenCalledTimes(3)
  })

  it('no lanza una segunda consulta mientras otra sigue en vuelo', async () => {
    let release: (v: unknown) => void = () => {}
    get.mockReturnValue(new Promise(r => { release = r }))
    const s = useExternalPlayerStatus({ apiBase: ref('/x'), initial: base })

    void s.refresh()
    void s.refresh()
    expect(get).toHaveBeenCalledTimes(1)

    release({ data: { success: true, data: base } })
  })
})
