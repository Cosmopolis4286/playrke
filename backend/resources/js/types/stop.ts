export interface StopCategory { id: string; name: string; name_es: string | null }

export interface StopRound {
  id: string
  number: number
  letter: string
  status: 'open' | 'stopped' | 'closed'
  categories: StopCategory[]
  started_at_ms: number
  ends_at_ms: number
  grace_ends_at_ms: number | null
}

export interface StopStanding { user_id: string; name: string; total_score: number; position: number | null }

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

export interface StopSnapshot {
  game: { id: string; status: 'waiting' | 'playing' | 'finished' | 'cancelled'; current_round: number }
  standings: StopStanding[]
  server_now_ms: number
  round: StopRound | null
  my_answers: Record<string, string>
  my_votes: Record<string, 'approve' | 'reject'>
  reveal: StopReveal | null
}
