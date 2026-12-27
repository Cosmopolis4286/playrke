import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useStopSounds } from './useStopSounds'

const started = vi.fn()

class FakeAudioContext {
  currentTime = 0
  destination = {}
  createOscillator() { return { frequency: { value: 0 }, connect: (n: unknown) => n, start: started, stop: vi.fn() } }
  createGain() { return { gain: { setValueAtTime: vi.fn(), exponentialRampToValueAtTime: vi.fn() }, connect: (n: unknown) => n } }
}

describe('useStopSounds', () => {
  beforeEach(() => {
    localStorage.clear()
    started.mockClear()
    vi.stubGlobal('AudioContext', FakeAudioContext)
  })

  it('suena un tono por nota y respeta el silencio guardado en el dispositivo', () => {
    const s = useStopSounds()
    s.play('reveal')
    expect(started).toHaveBeenCalledTimes(3)

    s.toggle()
    expect(s.enabled.value).toBe(false)
    s.play('tick')
    expect(started).toHaveBeenCalledTimes(3)
    expect(useStopSounds().enabled.value).toBe(false) // la preferencia persiste
  })

  it('sin Web Audio no falla', () => {
    vi.stubGlobal('AudioContext', undefined)
    expect(() => useStopSounds().play('stop')).not.toThrow()
  })
})
