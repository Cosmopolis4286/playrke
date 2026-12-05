export interface ResultFacts {
  rank: number
  totalPlayers: number
  correctAnswers: number
  totalQuestions: number
}

export type StatTone = 'good' | 'warn' | 'bad'

/** Porcentaje de aciertos sobre las preguntas de la partida (0–100). */
export function accuracyPercent({ correctAnswers, totalQuestions }: Pick<ResultFacts, 'correctAnswers' | 'totalQuestions'>): number {
  if (totalQuestions <= 0) return 0
  return Math.min(100, Math.round((correctAnswers / totalQuestions) * 100))
}

export function accuracyTone(percent: number): StatTone {
  if (percent >= 70) return 'good'
  if (percent >= 50) return 'warn'
  return 'bad'
}

/** Medalla del puesto: podio para los tres primeros, genérica para el resto. */
export function rankMedal(rank: number): string {
  return ({ 1: '🥇', 2: '🥈', 3: '🥉' } as Record<number, string>)[rank] ?? '🏅'
}

/**
 * Titular según el desempeño real. No felicita sin aciertos ni al último
 * lugar, aunque esté en el podio (p. ej. 2.º de 2).
 */
export function resultHeadline(facts: ResultFacts, name: string): string {
  if (facts.correctAnswers === 0) return `¡Gracias por jugar, ${name}!`
  if (facts.rank === 1) return `¡Ganaste, ${name}!`
  if (facts.rank <= 3 && facts.rank < facts.totalPlayers) return `¡Felicitaciones, ${name}!`
  return `¡Buen intento, ${name}!`
}
