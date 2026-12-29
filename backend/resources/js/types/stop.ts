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

/** Partida pública en curso que se puede mirar (modo espectador). */
export interface StopLiveRoom { game_id: string; title: string; locale: string; host: string; players: number; round: number; rounds: number; mine: boolean }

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
  id: string
  user_id: string
  user_name: string
  category_id: string
  text: string
  translation_es: string | null
  word_id: string | null
  status: 'valid' | 'invalid' | 'pending_review' | 'pending'
  /** Por qué no sumó (o por qué está en revisión): empty | wrong_letter | blocked_word | rejected_word | unknown_word… */
  reason?: string | null
  points: number
}

export interface StopReveal {
  round: StopRound
  stopper_id: string | null
  stop_adjustment: number
  /** Cuándo termina la revisión (ms del servidor) y si después viene el resultado final. */
  next_round_at_ms?: number | null
  is_last_round?: boolean
  round_totals: Record<string, number>
  standings: StopStanding[]
  answers: StopRevealAnswer[]
}

export interface StopRoomInfo { title: string; locale: string; visibility: 'public' | 'private'; practice?: boolean; is_host: boolean; code: string | null }

export type StopViewer = 'host' | 'player' | 'spectator'

export interface StopSnapshot {
  /** Quién mira: el anfitrión, un jugador o un espectador (solo mira: no responde, ni pulsa STOP, ni vota, ni reporta). */
  viewer?: StopViewer
  room: StopRoomInfo | null
  game: { id: string; status: 'waiting' | 'playing' | 'finished' | 'cancelled'; current_round: number; rematch_game_id?: string | null }
  standings: StopStanding[]
  server_now_ms: number
  round: StopRound | null
  my_answers: Record<string, string>
  my_votes: Record<string, 'approve' | 'reject'>
  my_reports?: string[]
  /** Partida terminada: XP y logros que recibió el jugador (null o ausente si no hubo recompensa). */
  my_rewards?: { xp: number; won: boolean; achievements: string[] } | null
  reveal: StopReveal | null
}

/** Paginación del lobby (GET /stop/lobby): `total` cuenta solo salas públicas abiertas que el jugador puede ver. */
export interface StopLobbyMeta { page: number; per_page: number; total: number; last_page: number }

/** Aviso en tiempo real del lobby (canal privado `stop.lobby`): solo salas públicas, sin código de acceso. */
export type StopLobbyEvent =
  | { action: 'upsert'; game_id: string; room: Omit<StopLobbyRoom, 'mine'>; server_timestamp: number }
  | { action: 'remove'; game_id: string; room: null; server_timestamp: number }

/** Informe de balance de Stop (`stop:report`): recuentos y tasas, sin datos de jugadores. */
export interface StopBalanceReport {
  games: number
  cancelled_games: number
  players: number
  avg_players_per_game: number
  players_left: number
  rematches: number
  rounds: { closed: number; stopped_by_player: number; expired: number; stop_rate: number | null; avg_stop_after_seconds: number | null; stop_bonus: number; stop_penalty: number; penalty_rate: number | null }
  answers: { total: number; fill_rate: number | null; by_status: Record<string, number>; by_reason: Record<string, number>; unknown_rate: number | null; invalid_rate: number | null; points_distribution: Record<string, number> }
  letters: Record<string, { rounds: number; answers: number; unknown_rate: number; invalid_rate: number }>
  categories: Record<string, { answers: number; unknown_rate: number; invalid_rate: number }>
  dictionary: Record<string, number>
  invitations: { sent: number; by_status: Record<string, number>; acceptance_rate: number | null }
  top_unknown_words: Array<{ word: string; category: string; times: number }>
  reports: { total: number; by_reason: Record<string, number>; hidden_answers: number; top_words: Array<{ word: string; times: number }> }
  alerts: string[]
}

/** Salud en vivo de Stop (`stop:health`). */
export interface StopHealthSnapshot {
  live: { playing_games: number; players_in_play: number; waiting_rooms: number }
  stuck: { rounds_not_closed: number; games_not_advancing: number; waiting_rooms_not_cancelled: number }
  close_latency: { samples: number; avg_seconds: number | null; p95_seconds: number | null; max_seconds: number | null }
  queue: { name: string; size: number | null }
  pending_words: Record<string, { pending: number; cap: number }>
  alerts: string[]
}

export interface StopMetricsPayload { days: number; report: StopBalanceReport; health: StopHealthSnapshot; generated_at: string }

/** Estadísticas acumuladas del jugador (`GET /stop/stats`). `rank` es null hasta jugar el mínimo de partidas. */
export interface StopMyStats {
  games_played: number
  games_won: number
  win_rate: number
  total_points: number
  best_game_score: number
  answers_total: number
  answers_valid: number
  valid_rate: number
  stops_pressed: number
  rank: number | null
}

export interface StopLeaderboardEntry { rank: number; is_me: boolean; name: string; games_played: number; games_won: number; total_points: number }

export interface StopStatsPayload { me: StopMyStats; leaderboard: StopLeaderboardEntry[]; min_games: number }
