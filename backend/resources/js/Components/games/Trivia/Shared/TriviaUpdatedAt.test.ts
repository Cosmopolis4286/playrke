import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import TriviaUpdatedAt from './TriviaUpdatedAt.vue'

describe('TriviaUpdatedAt', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2027-01-01T12:00:00Z'))
  })
  afterEach(() => vi.useRealTimers())

  it('no muestra nada sin hora', () => {
    expect(mount(TriviaUpdatedAt, { props: { at: null } }).find('[data-testid="trivia-updated-at"]').exists()).toBe(false)
  })

  it('dice cuánto hace se calculó y se va actualizando solo', async () => {
    const w = mount(TriviaUpdatedAt, { props: { at: '2027-01-01T11:59:50Z' } })
    expect(w.text()).toBe('Actualizado hace unos segundos')

    vi.setSystemTime(new Date('2027-01-01T12:03:00Z'))
    await vi.advanceTimersByTimeAsync(30_000)
    expect(w.text()).toBe('Actualizado hace 3 min')

    vi.setSystemTime(new Date('2027-01-01T14:30:00Z'))
    await vi.advanceTimersByTimeAsync(30_000)
    expect(w.text()).toBe('Actualizado hace 2 h')
  })

  it('una hora inválida no muestra nada', () => {
    expect(mount(TriviaUpdatedAt, { props: { at: 'nada' } }).text()).toBe('')
  })
})
