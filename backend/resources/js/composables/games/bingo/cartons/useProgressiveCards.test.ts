import { describe, expect, it } from 'vitest'
import { ref } from 'vue'
import { useProgressiveCards } from './useProgressiveCards'

const make = (n: number) => Array.from({ length: n }, (_, i) => ({ id: `c${i}`, win: false }))

describe('useProgressiveCards', () => {
  it('muestra todo cuando la lista cabe en una página', () => {
    const cards = ref(make(10))
    const { visible, hiddenCount } = useProgressiveCards(() => cards.value, c => c.win, 60)
    expect(visible.value).toHaveLength(10)
    expect(hiddenCount.value).toBe(0)
  })

  it('limita a la primera página y cuenta los ocultos', () => {
    const cards = ref(make(200))
    const { visible, hiddenCount } = useProgressiveCards(() => cards.value, c => c.win, 60)
    expect(visible.value).toHaveLength(60)
    expect(hiddenCount.value).toBe(140)
  })

  it('no oculta nunca un cartón ganador lejano y conserva el orden', () => {
    const cards = ref(make(200))
    cards.value[150].win = true
    const { visible, hiddenCount } = useProgressiveCards(() => cards.value, c => c.win, 60)
    expect(visible.value).toHaveLength(61)
    expect(visible.value[60].id).toBe('c150')
    expect(hiddenCount.value).toBe(139)
  })

  it('revealAll muestra todos y reacciona a cartones nuevos', () => {
    const cards = ref(make(100))
    const { visible, hiddenCount, revealAll } = useProgressiveCards(() => cards.value, c => c.win, 60)
    revealAll()
    expect(visible.value).toHaveLength(100)
    expect(hiddenCount.value).toBe(0)
    cards.value = make(120)
    expect(visible.value).toHaveLength(120)
  })
})
