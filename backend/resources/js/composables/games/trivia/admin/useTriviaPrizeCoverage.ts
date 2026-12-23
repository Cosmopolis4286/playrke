import { computed } from 'vue'

export interface PrizeCoverageInput {
  prize_model: 'guaranteed' | 'pool'
  prize_type?: 'accumulated' | 'fixed'
  prize_amount: number
  sponsor_prize: number
  prize_currency_id: string
  entry_fee: number
  entry_currency_id: string
  max_players: number
}

export interface PrizeCoverage {
  /** Premio garantizado que respalda la plataforma (sin el aporte del sponsor, que lo pone un tercero). */
  prize: number
  /** Jugadores que deben inscribirse para que las entradas cubran ese premio. */
  breakEvenPlayers: number
  maxPlayers: number
  /** Ni con la sala llena las entradas cubren el premio. */
  exceedsCapacity: boolean
}

/**
 * Cuánto cubren las entradas del premio garantizado. Solo aplica a un premio garantizado fijo con cuota de entrada
 * en la misma moneda que el premio: en una sala gratis el premio es una promoción deliberada, y con monedas
 * distintas no se pueden comparar sin convertir. Es un aviso, no un bloqueo: la decisión es del organizador.
 */
export function prizeCoverage(f: PrizeCoverageInput): PrizeCoverage | null {
  const prize = Number(f.prize_amount)
  const fee = Number(f.entry_fee)
  const maxPlayers = Math.floor(Number(f.max_players))

  if (f.prize_model !== 'guaranteed' || (f.prize_type !== undefined && f.prize_type !== 'fixed')) return null
  if (!(prize > 0) || !(fee > 0) || !(maxPlayers > 0)) return null
  if (!f.prize_currency_id || f.prize_currency_id !== f.entry_currency_id) return null

  const breakEvenPlayers = Math.ceil(prize / fee - 1e-9)

  return { prize, breakEvenPlayers, maxPlayers, exceedsCapacity: breakEvenPlayers > maxPlayers }
}

export function useTriviaPrizeCoverage(form: PrizeCoverageInput) {
  return computed(() => prizeCoverage(form))
}
