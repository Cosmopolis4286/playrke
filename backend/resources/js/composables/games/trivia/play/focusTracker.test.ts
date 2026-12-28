import { describe, expect, it } from 'vitest'
import { createFocusTracker, type VisibilityDoc } from './focusTracker'

function setup() {
  let clock = 1_000
  const listeners: Array<() => void> = []
  const doc: VisibilityDoc = {
    visibilityState: 'visible',
    addEventListener: (_type, cb) => { listeners.push(cb) },
    removeEventListener: () => {}
  }
  const tracker = createFocusTracker(doc, () => clock)
  tracker.attach()
  const change = (state: VisibilityDoc['visibilityState'], at: number) => { clock = at; doc.visibilityState = state; listeners.forEach((cb) => cb()) }
  return { tracker, change, at: (t: number) => { clock = t } }
}

describe('focusTracker', () => {
  it('cuenta las salidas de la pestaña y el tiempo fuera con la pregunta abierta', () => {
    const { tracker, change } = setup()
    tracker.start()
    change('hidden', 2_000)
    change('visible', 5_000)
    change('hidden', 6_000)
    change('visible', 6_500)

    expect(tracker.snapshot()).toEqual({ blurCount: 2, hiddenMs: 3_500 })
  })

  it('no cuenta lo que pasa sin pregunta abierta ni después de responder', () => {
    const { tracker, change } = setup()
    change('hidden', 1_500) // aún no hay pregunta
    change('visible', 1_800)
    tracker.start()
    change('hidden', 2_000)
    change('visible', 2_400)
    tracker.stop()
    change('hidden', 3_000) // ya respondió
    change('visible', 9_000)

    expect(tracker.snapshot()).toEqual({ blurCount: 1, hiddenMs: 400 })
  })

  it('si responde con la pestaña aún oculta suma lo transcurrido hasta ahora', () => {
    const { tracker, change, at } = setup()
    tracker.start()
    change('hidden', 2_000)
    at(2_700)

    expect(tracker.snapshot()).toEqual({ blurCount: 1, hiddenMs: 700 })
  })

  it('una pregunta nueva empieza desde cero', () => {
    const { tracker, change } = setup()
    tracker.start()
    change('hidden', 2_000)
    change('visible', 3_000)
    tracker.start()

    expect(tracker.snapshot()).toEqual({ blurCount: 0, hiddenMs: 0 })
  })
})
