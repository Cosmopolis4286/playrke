/** Letra y color de acento de cada opción de respuesta (A–D). */
export const ANSWER_OPTIONS = [
  { letter: 'A', accent: '#a855f7' },
  { letter: 'B', accent: '#0ea5e9' },
  { letter: 'C', accent: '#22d3ee' },
  { letter: 'D', accent: '#a855f7' }
] as const

/**
 * Estado visual de una opción:
 * - idle: elegible.
 * - selected: elegida por el jugador, esperando la revelación.
 * - correct / wrong: revelada (la correcta, o la elegida por error).
 * - dimmed: descartada tras responder o revelar.
 */
export type AnswerOptionState = 'idle' | 'selected' | 'correct' | 'wrong' | 'dimmed'
