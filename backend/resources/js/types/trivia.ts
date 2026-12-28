// ── Room ──────────────────────────────────────────────────────────────────────
export type GameMode = 'free_for_all' | 'teams' | 'duel'

export interface Team {
  id: string
  name: string
  color?: string
  icon?: string
  maxPlayers: number
  currentPlayers: number
}

export interface Room {
  id: string
  code: string
  title: string
  description?: string
  category?: string
  hostId: string
  /** private: fuera del lobby, se entra con el código. */
  visibility?: 'public' | 'private'
  status: 'waiting' | 'playing' | 'paused' | 'finished' | 'cancelled'
  gameMode?: GameMode
  maxPlayers: number
  /** Jugadores necesarios para iniciar (sin contar al anfitrión). */
  minPlayers?: number
  questionCount: number
  timePerQuestion: number
  currentPlayers: number
  scheduledAt?: string
  entryFee?: number | null
  entryCurrencyId?: string | null
  entryCurrencySymbol?: string | null
  prizeAmount?: number | null
  prizeCurrencyId?: string | null
  prizeType?: 'fixed' | 'accumulated' | null
  createdAt: string
  updatedAt: string
}

// ── Player ────────────────────────────────────────────────────────────────────
export interface Player {
  id: string
  name: string
  roomCode: string
  teamId?: string | null
  joinedAt?: string | null
  score?: number
  correctAnswers?: number
  wrongAnswers?: number
  averageResponseTime?: number
  maxStreak?: number
  position?: number
  isHost?: boolean
}

// ── Question ──────────────────────────────────────────────────────────────────
export interface Question {
  id: string
  text: string
  image?: string | null
  options: string[]
  correctOptionIndex: number
  timeLimit: number
  points: number
  category?: string
  difficulty?: 'easy' | 'medium' | 'hard'
  orderIndex?: number
  totalQuestions?: number
  /** Inicio de la pregunta según el reloj del servidor (ms epoch). */
  startedAtMs?: number | null
  /** Vencimiento según el reloj del servidor (ms epoch); incluye extra_time propio. */
  deadlineMs?: number | null
}

// ── Game ──────────────────────────────────────────────────────────────────────
export type GameState = 'waiting' | 'answering' | 'closed' | 'finished'

export interface Game {
  id: string
  roomId: string
  gameCode: string
  status: 'playing' | 'paused' | 'finished' | 'cancelled'
  currentQuestionIndex: number
  totalQuestions: number
  playerCount: number
  timePerQuestion: number
  winnerUserId?: string
  startedAt?: string
  endedAt?: string
}

// ── Answer ────────────────────────────────────────────────────────────────────
export interface AnswerPayload {
  question_id: string
  selected_option_index: number   // -1 = tiempo agotado
  response_time_ms: number
  client_id?: string
}

export interface AnswerResult {
  success: boolean
  question_id?: string
  is_correct: boolean
  is_late: boolean
  points_earned: number
  correct_option_index: number
  current_score: number
}

// ── Power-ups ─────────────────────────────────────────────────────────────────
export type PowerUpType = 'fifty_fifty' | 'double_points' | 'skip' | 'extra_time'

/** Usos restantes por tipo (0 si ya se usó, ausente el tipo si la sala no lo habilita). */
export type PowerUpsAvailable = Partial<Record<PowerUpType, number>>

export interface PowerUpResponse {
  success: boolean
  message?: string
  type?: PowerUpType
  hidden_indexes?: number[]  // solo fifty_fifty
  bonus_ms?: number          // solo extra_time
}

// ── Score ─────────────────────────────────────────────────────────────────────
export interface Score {
  id: string
  gameId: string
  playerId: string
  finalScore: number
  correctAnswers: number
  wrongAnswers: number
  averageResponseTimeMs: number
  position?: number
  maxStreak: number
  isWinner: boolean
  totalQuestions: number
}

/** Estadísticas de un jugador para el resumen de resultados (PlayerScore.vue, Results.vue). */
export interface GameStats {
  score: number
  correctAnswers: number
  wrongAnswers: number
  accuracy: number
  averageResponseTime: number
  maxStreak?: number
  position?: number
}

// ── WebSocket events (broadcastWith payloads) ─────────────────────────────────
export interface WsPlayerJoined {
  player: { id: string; name: string; teamId?: string | null }
  current_player_count: number
}

/** Entradas juntadas en un solo aviso; `overflow` = cuántas más entraron y no caben (se recarga la lista por HTTP). */
export interface WsPlayersJoined {
  players: Array<{ id: string; name: string; teamId?: string | null }>
  overflow: number
  current_player_count: number
}

export interface WsPlayerLeft {
  player_id: string
  current_player_count: number
  reason: string
}

export interface WsGameStarted {
  game_id: string
  room_code: string
  total_questions: number
  time_per_question: number
}

export interface WsQuestionSent {
  game_id: string
  question_index: number
  total_questions: number
  question: Question
  server_timestamp: number  // ms epoch — para compensar latencia de red en el timer
}

export interface WsGameFinished {
  game_id: string
  leaderboard: Array<{ player_id: string; name: string; score: number; position: number }>
}

export interface WsGameCancelled {
  game_id: string
  reason: string
}

export interface WsGamePaused {
  game_id: string
  reason: string
}

export interface WsGameResumed {
  game_id: string
  remaining_seconds: number
  /** Nuevo vencimiento de la pregunta en curso, ya corrido por la pausa. */
  deadline_ms?: number | null
  server_timestamp?: number
}

/** La pregunta dejó de aceptar respuestas: revelación para toda la sala. */
export interface QuestionReveal {
  question_id: string
  correct_option_index: number
  /** Cuántos jugadores eligieron cada opción (índice = opción). */
  distribution: number[]
  answered_count: number
  player_count: number
  next_question_at_ms: number
  is_last_question?: boolean
  /** Por qué es esa la respuesta (si la pregunta la trae); solo llega con la pregunta cerrada. */
  explanation?: string | null
}

export interface WsQuestionClosed extends QuestionReveal {
  game_id: string
  question_index: number
  total_questions: number
  is_last_question: boolean
  reveal_seconds: number
  reason: 'all_answered' | 'timeout' | string
  server_timestamp: number
}

/**
 * Respuesta propia ya registrada para la pregunta en curso (restaurada al
 * recargar). El resultado solo viene con la pregunta ya cerrada.
 */
export interface MyAnswer {
  question_id: string
  selected_option_index: number
  is_late: boolean
  is_correct?: boolean
  points_earned?: number
  correct_option_index?: number
}

/** Resultado individual de una pregunta, recibido al cerrarse. */
export interface PlayerQuestionResult {
  question_id: string
  is_correct: boolean
  points_earned: number
  correct_option_index: number
  current_score: number
}

/** Props de la página de juego (TriviaGameController::play). */
/** Habilidades de Trivia Battle. */
export type BattleAbilityKey = 'bet' | 'hint' | 'purge' | 'sabotage' | 'shield' | 'time_drain'

export interface BattleAbilityInfo {
  key: BattleAbilityKey
  label: string
  cost: number
  cooldown: number
  requires_target: boolean
  is_attack: boolean
}

export interface BattleEffect {
  type: string
  from: number
  until: number
  value: number
}

export interface BattleOpponent {
  id: string
  name: string
}

/** Estado propio de batalla al cargar la página (null en salas clásicas). */
export interface BattleSnapshot {
  /** Pista vigente en la pregunta actual (al recargar). */
  hint?: { question_id: string; hidden_indexes: number[] } | null
  energy: number
  max_energy: number
  /** Habilidad → índice de pregunta hasta el cual sigue en enfriamiento. */
  cooldowns: Record<string, number>
  effects: BattleEffect[]
  abilities: BattleAbilityInfo[]
  opponents: BattleOpponent[]
}

/** Evento privado `trivia.battle.state`. */
export interface WsBattleState {
  game_id: string
  energy: number
  effects: BattleEffect[]
  question_index: number
  time_limit_ms: number
}

/** Resumen propio de batalla en la pantalla de resultados (null en salas clásicas). */
export interface BattleSummary {
  abilities: { label: string; uses: number }[]
  energy_spent: number
  final_energy: number
  hits_landed: number
  hits_blocked: number
  hits_received: number
  hits_shielded: number
}

/** Evento privado `trivia.battle.hint`. */
export interface WsBattleHint {
  game_id: string
  question_id: string
  hidden_indexes: number[]
}

export interface BattleAttackAnnouncement {
  actor_id: string
  target_id: string | null
  ability: string
  label: string
  outcome: string | null
}

/** Evento público `trivia.battle.announcement`. */
export interface WsBattleAnnouncement {
  game_id: string
  question_index: number
  attacks: BattleAttackAnnouncement[]
}

export interface TriviaPlayProps {
  battle?: BattleSnapshot | null
  room: {
    id: string
    code: string
    title: string
    potAmount: number
    currentPlayers: number
    maxPlayers: number
  }
  game: {
    id: string
    currentQuestion: number
    totalQuestions: number
    isPaused: boolean
  }
  question: Question | null
  myAnswer: MyAnswer | null
  reveal: QuestionReveal | null
  score: number
  /** Reloj del servidor al renderizar (ms epoch). */
  serverNowMs: number
  player: {
    id: string
    name: string
    avatar?: string
  }
  powerUps: PowerUpsAvailable | null
  isHost: boolean
}

// ── API response helpers ──────────────────────────────────────────────────────
export interface ApiResponse<T> {
  data: T
  message?: string
}

export interface ApiError {
  message: string
  errors?: Record<string, string[]>
}

// ── DTOs (internal) ───────────────────────────────────────────────────────────
export interface RoomDTO {
  id: string
  code: string
  title: string
  description?: string
  hostId: string
  status: string
  maxPlayers: number
  questionCount: number
  timePerQuestion: number
  currentPlayers: number
}

export interface PlayerDTO {
  id: string
  name: string
  roomCode: string
}
