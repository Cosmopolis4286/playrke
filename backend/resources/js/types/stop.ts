export interface StopLobbyRoom {
  game_id: string
  title: string
  locale: string
  host: string
  players: number
  max_players: number
  rounds: number
  round_seconds: number
  mine: boolean
}

/** Invitación directa recibida: la sala puede ser privada, así que no lleva código. */
export interface StopInvitation extends Omit<StopLobbyRoom, 'mine'> { id: string }

export interface StopCategory { id: string; name: string; name_es: string | null }

export interface StopRound {
  id: string
  number: number
  letter: string
  status: 'open' | 'stopped' | 'closed'
  categories: StopCategory[]
  started_at_ms: number
  stop_allowed_at_ms: number
  ends_at_ms: number
  grace_ends_at_ms: number | null
}

export interface StopStanding { user_id: string; name: string; total_score: number; position: number | null; left?: boolean }

export interface StopRevealAnswer {
  user_id: string
  user_name: string
  category_id: string
  text: string
  translation_es: string | null
  word_id: string | null
  status: 'valid' | 'invalid' | 'pending_review' | 'pending'
  points: number
}

export interface StopReveal {
  round: StopRound
  stopper_id: string | null
  stop_adjustment: number
  round_totals: Record<string, number>
  standings: StopStanding[]
  answers: StopRevealAnswer[]
}

export interface StopRoomInfo { title: string; locale: string; visibility: 'public' | 'private'; is_host: boolean; code: string | null }

export interface StopSnapshot {
  room: StopRoomInfo | null
  game: { id: string; status: 'waiting' | 'playing' | 'finished' | 'cancelled'; current_round: number }
  standings: StopStanding[]
  server_now_ms: number
  round: StopRound | null
  my_answers: Record<string, string>
  my_votes: Record<string, 'approve' | 'reject'>
  reveal: StopReveal | null
}

/** Paginación del lobby (GET /stop/lobby): `total` cuenta solo salas públicas abiertas que el jugador puede ver. */
export interface StopLobbyMeta { page: number; per_page: number; total: number; last_page: number }

/** Aviso en tiempo real del lobby (canal privado `stop.lobby`): solo salas públicas, sin código de acceso. */
export type StopLobbyEvent =
  | { action: 'upsert'; game_id: string; room: Omit<StopLobbyRoom, 'mine'>; server_timestamp: number }
  | { action: 'remove'; game_id: string; room: null; server_timestamp: number }
