import { describe, expect, it } from 'vitest'
import { accuracyPercent, accuracyTone, rankMedal, resultHeadline } from './resultsPresentation'

const facts = (over: Partial<Parameters<typeof resultHeadline>[0]> = {}) => ({
  rank: 1, totalPlayers: 4, correctAnswers: 3, totalQuestions: 5, ...over
})

describe('accuracyPercent', () => {
  it('redondea el porcentaje de aciertos', () => {
    expect(accuracyPercent({ correctAnswers: 1, totalQuestions: 3 })).toBe(33)
    expect(accuracyPercent({ correctAnswers: 5, totalQuestions: 5 })).toBe(100)
  })

  it('no divide entre cero y no pasa de 100', () => {
    expect(accuracyPercent({ correctAnswers: 2, totalQuestions: 0 })).toBe(0)
    expect(accuracyPercent({ correctAnswers: 9, totalQuestions: 5 })).toBe(100)
  })
})

describe('accuracyTone', () => {
  it('clasifica por umbrales', () => {
    expect(accuracyTone(70)).toBe('good')
    expect(accuracyTone(69)).toBe('warn')
    expect(accuracyTone(50)).toBe('warn')
    expect(accuracyTone(49)).toBe('bad')
  })
})

describe('rankMedal', () => {
  it('da podio a los tres primeros y medalla genérica al resto', () => {
    expect([1, 2, 3, 4].map(rankMedal)).toEqual(['🥇', '🥈', '🥉', '🏅'])
  })
})

describe('resultHeadline', () => {
  it('agradece cuando no hubo aciertos, incluso en primer lugar', () => {
    expect(resultHeadline(facts({ correctAnswers: 0 }), 'Ana')).toBe('¡Gracias por jugar, Ana!')
  })

  it('celebra al ganador', () => {
    expect(resultHeadline(facts(), 'Ana')).toBe('¡Ganaste, Ana!')
  })

  it('felicita al podio que no es el último', () => {
    expect(resultHeadline(facts({ rank: 3 }), 'Ana')).toBe('¡Felicitaciones, Ana!')
  })

  it('no felicita al último lugar aunque esté en el podio', () => {
    expect(resultHeadline(facts({ rank: 2, totalPlayers: 2 }), 'Ana')).toBe('¡Buen intento, Ana!')
  })

  it('anima al resto', () => {
    expect(resultHeadline(facts({ rank: 6, totalPlayers: 10 }), 'Ana')).toBe('¡Buen intento, Ana!')
  })
})
