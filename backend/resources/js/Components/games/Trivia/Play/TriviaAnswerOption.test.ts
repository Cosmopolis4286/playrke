import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import TriviaAnswerOption from './TriviaAnswerOption.vue'

const base = { letter: 'B', text: 'Lyon', accent: '#0ea5e9' }

describe('TriviaAnswerOption (accesibilidad)', () => {
  it('describe la opción sin estado', () => {
    const button = mount(TriviaAnswerOption, { props: base }).get('button')
    expect(button.attributes('aria-label')).toBe('Opción B: Lyon')
    expect(button.attributes('aria-pressed')).toBeUndefined()
  })

  it('dice con palabras cuál es la elegida, la correcta y la incorrecta', () => {
    const label = (state: 'selected' | 'correct' | 'wrong') =>
      mount(TriviaAnswerOption, { props: { ...base, state } }).get('button').attributes('aria-label')

    expect(label('selected')).toBe('Opción B: Lyon, tu respuesta')
    expect(label('correct')).toBe('Opción B: Lyon, respuesta correcta')
    expect(label('wrong')).toBe('Opción B: Lyon, tu respuesta, incorrecta')
  })

  it('incluye el porcentaje de la sala en la revelación y marca la opción elegida como pulsada', () => {
    const wrapper = mount(TriviaAnswerOption, { props: { ...base, state: 'wrong', share: 40 } })
    expect(wrapper.get('button').attributes('aria-label')).toContain('la eligió el 40% de la sala')
    expect(wrapper.get('button').attributes('aria-pressed')).toBe('true')
  })
})
