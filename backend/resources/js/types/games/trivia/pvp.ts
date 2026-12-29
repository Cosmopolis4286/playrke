export interface PvpCurrency {
  currency_id: string
  iso: string
  symbol: string
  entries: number[]
}

export interface PvpPayout {
  rank: number
  percent: number
}

export type PvpTicketStatus = 'searching' | 'matching' | 'matched' | 'cancelled' | 'expired' | 'failed'

export interface PvpStatus {
  status: PvpTicketStatus
  size: number
  entry: number
  currency_id: string
  waited_seconds: number
  seconds_left: number
  game_id: string | null
  fail_reason: string | null
  message: string | null
  /** Código del reto entre amigos (null en la búsqueda abierta). */
  challenge_code: string | null
  /** Jugadores ya dentro del reto (solo mientras espera). */
  joined: number | null
}

export interface PvpProps {
  enabled: boolean
  currencies: PvpCurrency[]
  sizes: number[]
  rake_percent: number
  /** Reparto del premio neto por tamaño de mesa. */
  payouts: Record<string, PvpPayout[]>
  search_timeout: number
  status: PvpStatus | null
}

export interface PvpPreview {
  opponents: number
  pot: number
  rake: number
  net: number
  prizes: { rank: number, amount: number }[]
}
