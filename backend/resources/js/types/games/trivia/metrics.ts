export interface TriviaRange { from: string; to: string }

export type QuestionFlag = 'too_easy' | 'too_hard' | 'suspect_key'

export interface TriviaQuestionMetric {
  question_id: string
  text: string
  category: string | null
  difficulty: string | null
  is_active: boolean
  times_used: number
  games: number
  answers: number
  correct_pct: number
  avg_ms: number | null
  skipped_pct: number
  top_option: number | null
  top_option_pct: number | null
  correct_option: number | null
  flags: QuestionFlag[]
}

export interface TriviaGroupMetric { key: string; questions: number; answers: number; correct_pct: number; avg_ms: number }

export interface TriviaQuestionsMetrics {
  range: TriviaRange
  min_sample: number
  questions_answered: number
  active_without_answers: number
  flagged: number
  by_category: TriviaGroupMetric[]
  by_difficulty: TriviaGroupMetric[]
  questions: TriviaQuestionMetric[]
}

export interface TriviaFunnelMetrics {
  range: TriviaRange
  rooms: Record<string, number>
  funnel: { step: string; label: string; count: number; pct: number | null }[]
  lobby_abandoned: number
  lobby_abandoned_pct: number | null
  curve: { question: number; games: number; players: number; answered: number; answered_pct: number | null }[]
  curve_note: string
}

export interface TriviaRoomEconomy {
  code: string
  title: string
  category: string | null
  prize_model: string | null
  players: number
  max_players: number
  occupancy_pct: number | null
  entries_usd: number
  sponsor_usd: number
  prizes_usd: number
  margin_usd: number
}

export interface TriviaEconomyMetrics {
  range: TriviaRange
  rooms_created: number
  rooms_closed: number
  rooms_cancelled: number
  totals: { entries_usd: number; sponsor_usd: number; prizes_usd: number; margin_usd: number }
  avg_occupancy_pct: number | null
  by_category: { category: string; rooms: number; players: number; entries_usd: number; margin_usd: number }[]
  rooms: TriviaRoomEconomy[]
  note: string
}

export interface TriviaDisputesMetrics {
  range: TriviaRange
  total: number
  winners_in_range: number
  dispute_pct: number | null
  avg_hours_after_room_end: number | null
  by_code: { code: string; label: string; disputes: number; prize_amount: number }[]
  recent: { room_code: string; title: string; code: string; reason: string; disputed_at: string; prize_won: number }[]
}

/** Motivos al disputar un premio (mismos códigos que TriviaParticipant::DISPUTE_REASON_CODES). */
export const TRIVIA_DISPUTE_REASONS: { code: string; label: string }[] = [
  { code: 'wrong_answer_key', label: 'Clave de la pregunta incorrecta' },
  { code: 'suspected_cheating', label: 'Sospecha de trampa o fraude' },
  { code: 'multi_account', label: 'Cuentas múltiples' },
  { code: 'technical_error', label: 'Error técnico del juego' },
  { code: 'payment_issue', label: 'Problema de pago' },
  { code: 'other', label: 'Otro' }
]

export interface TriviaPowerUpsMetrics {
  range: TriviaRange
  total_uses: number
  users: number
  ticket_pct: number | null
  baseline_correct_pct: number | null
  by_type: { type: string; label: string; uses: number; free: number; tickets: number; users: number; answered: number; correct_pct: number | null; lift_pts: number | null }[]
  players_vs_winners: Record<'used' | 'not_used', { players: number; winners: number; win_pct: number | null }>
  note: string
}

export interface TriviaRetentionStats {
  new_players: number
  paid_first_pct: number | null
  d7: { eligible: number; returned: number; pct: number | null }
  d30: { eligible: number; returned: number; pct: number | null }
}

export interface TriviaRetentionMetrics {
  range: TriviaRange
  totals: TriviaRetentionStats
  by_week: (TriviaRetentionStats & { week: string })[]
  signup_to_first_game: { same_day: number; within_week: number; older: number }
  note: string
}

export interface TriviaAntiCheatMetrics {
  range: TriviaRange
  flags: {
    total: number
    users: number
    per_1000_answers: number | null
    by_signal: { signal: string; label: string; flags: number; users: number; suspensions: number }[]
  }
  suspensions: { created: number; resolved: number; confirmed: number; false_positive: number; false_positive_pct: number | null }
  top_games: { game_id: string; room: string; room_code: string | null; flags: number }[]
  fast_accurate_players: { username: string; answers: number; avg_ms: number; correct_pct: number }[]
  fast_threshold_ms: number
}

export interface TriviaDifficultyMetrics {
  range: TriviaRange
  min_sample: number
  thresholds: { easy_from_pct: number; hard_below_pct: number }
  matrix: { category: string; declared: string; questions: number; answers: number; correct_pct: number; avg_ms: number }[]
  mismatch_count: number
  mismatches: { question_id: string; text: string; category: string | null; declared: string; real: string; correct_pct: number; answers: number }[]
}

export interface TriviaLatencyGroup {
  key: string
  answers: number
  avg_delay_ms: number
  p95_delay_ms: number
  late_pct: number
  correct_pct: number
}

export interface TriviaLatencyMetrics {
  range: TriviaRange
  answers: number
  network_known_pct: number | null
  by_device: TriviaLatencyGroup[]
  by_network: TriviaLatencyGroup[]
  by_delay: { bucket: string; answers: number; late_pct: number | null }[]
  note: string
}

export interface TriviaPeakHoursMetrics {
  range: TriviaRange
  timezone: string
  peak_hour: number | null
  by_hour: { hour: number; registrations: number; games: number; players: number; avg_occupancy_pct: number | null }[]
  by_weekday: { dow: number; label: string; registrations: number; games: number; players: number }[]
  /** [día de la semana 0=domingo][hora 0-23] = inscripciones */
  heatmap: number[][]
}

export interface TriviaResponsibleGamingMetrics {
  range: TriviaRange
  players_with_limits: number
  self_excluded_now: number
  blocked: {
    total: number
    users: number
    by_reason: { self_excluded: number; limit_exceeded: number }
    by_period: { daily: number; weekly: number; monthly: number }
    amount_usd: number
  }
  paid_joins: number
  /** Inscripciones frenadas sobre (frenadas + de pago), en %. */
  blocked_pct: number | null
}

export interface TriviaPvpMetrics {
  enabled: boolean
  range: TriviaRange
  searching_now: number
  tickets: { total: number; matched: number; expired: number; cancelled: number; failed: number; challenge_matched: number; fill_pct: number | null }
  wait_seconds: { avg: number | null; p90: number | null }
  fail_reasons: Record<string, number>
  by_size: { size: number; players: number; tables: number }[]
  money: { currency: string; tables: number; collected: number; paid_out: number; house: number }[]
  abuse: { signal: string; flags: number; users: number }[]
}
