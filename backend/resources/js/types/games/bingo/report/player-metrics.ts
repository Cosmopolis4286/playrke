/** Respuestas de las métricas de jugadores (LTV) y compras rechazadas del Bingo. */

export interface PlayerMetricsSummary {
  players: number
  new_players?: number
  returning_players?: number
  spent_usd: number
  prize_usd: number
  /** Gasto − premios: lo que dejan los jugadores a la casa (antes de comisiones). */
  net_usd: number
  avg_spent_usd: number
}

export interface PlayerMetricsRow {
  user_id: string
  username: string
  rooms?: number
  cards: number
  spent_usd: number
  prize_usd: number
  net_usd: number
  first_purchase_at: string | null
  last_purchase_at: string | null
}

export interface RoomPlayersMetrics {
  summary: PlayerMetricsSummary
  top_players: PlayerMetricsRow[]
}

export interface PurchaseAttemptReason {
  error_code: string
  attempts: number
  users: number
  pct: number
  last_at: string | null
}

export interface PurchaseAttemptsSummary {
  total: number
  users: number
  /** Jugadores con una compra rechazada que luego sí compraron en esa sala. */
  recovered_users: number
  by_code: PurchaseAttemptReason[]
}

export interface RoomCardsMetrics {
  total: number
  custom: number
  custom_pct: number
  custom_winners: number
  special: number
  special_pct: number
  moved_free_space: number
  custom_surcharge_usd: number
  special_surcharge_usd: number
  surcharge_total_usd: number
}

export interface FunnelSource {
  source: string
  visitors: number
  buyers: number
  conversion_pct: number
}

export interface FunnelSummary {
  visitors: number
  buyers: number
  not_bought: number
  conversion_pct: number
  /** Minutos medios entre la primera visita y la primera compra (null si no hay datos). */
  avg_minutes_to_purchase: number | null
  by_source: FunnelSource[]
}

export interface ChannelRow {
  channel: string
  lots: number
  cards: number
  amount_usd: number
  pct: number
}

export interface ChannelsSummary {
  by_channel: ChannelRow[]
  /** IPs desde las que compraron 3 o más jugadores distintos (antifraude). */
  shared_ips: number
  /** Solo en el reporte global; la IP va enmascarada. */
  shared_ip_detail: { ip: string; users: number; lots: number }[]
}

/** Snapshot final de la sala (GET /bingo-rooms/{room}/stats), disponible al cerrarla. */
export interface RoomStatsSnapshot {
  total_lots: number
  total_cards: number
  total_players: number
  total_chips_drawn: number
  draw_duration_seconds: number | null
  capacity_cards: number | null
  occupancy_pct: number | string | null
  buyers: number | null
  new_players: number | null
  returning_players: number | null
  avg_ticket_usd: number | string | null
  bonus_used_usd: number | string | null
  refunded_usd: number | string | null
  surcharge_usd: number | string | null
  host_balls: number | null
  pauses_count: number | null
  paused_seconds: number | null
  announcements_count: number | null
  undone_balls: number | null
  calculated_at: string | null
}

export interface RoomsSummary {
  rooms: number
  avg_occupancy_pct: number | null
  avg_ticket_usd: number
  bonus_used_usd: number
  refunded_usd: number
  surcharge_usd: number
  new_players: number
  returning_players: number
  live_rooms: number
  host_balls: number
  total_chips: number
  pauses_count: number
  paused_seconds: number
  announcements_count: number
  undone_balls: number
}

export interface RoomFunnelMetrics {
  funnel: FunnelSummary
  channels: ChannelsSummary
}

export interface NearWinsSummary {
  rounds: number
  players: number
  events: number
  cards: number
  avg_balls_drawn: number
  bought_again: number
  bought_again_pct: number
  top_players: { username: string; rounds: number; cards: number; last_at: string | null }[]
}

export interface PayoutsSummary {
  by_status: Record<'waiting' | 'processing' | 'claimed' | 'suspended' | 'disputed' | 'cancelled', number>
  paid_prizes: number
  paid_usd: number
  avg_seconds_to_pay: number
  max_seconds_to_pay: number
  unpaid_oldest: {
    prize_id: string
    username: string | null
    status: string
    usd_amount: number
    created_at: string | null
    age_seconds: number
  }[]
}

/** Texto legible del estado de un premio. */
export const PRIZE_STATUS_LABELS: Record<string, string> = {
  waiting: 'Esperando',
  processing: 'Procesando',
  claimed: 'Pagado',
  suspended: 'Suspendido',
  disputed: 'En disputa',
  cancelled: 'Cancelado'
}

export interface ConfigChangeItem {
  id: string
  room_id: string
  username: string | null
  actor_role: string | null
  had_sales: boolean
  created_at: string | null
  changes: { field: string; from: unknown; to: unknown }[]
}

export interface ConfigChangesSummary {
  total: number
  rooms: number
  after_sales: number
  items: ConfigChangeItem[]
}

export interface ResponsibleGamingSummary {
  players_with_limits: number
  with_daily: number
  with_weekly: number
  with_monthly: number
  self_excluded_now: number
  self_excluded_in_range: number
  blocked_by_limit: number
  blocked_by_exclusion: number
}

/** Estado de juego responsable del jugador (GET /bingo/responsible-gaming/data). */
export interface ResponsibleGamingState {
  limits: Record<'daily' | 'weekly' | 'monthly', number | null>
  spent: Record<'daily' | 'weekly' | 'monthly', number>
  /** Desglose del gasto por juego (Bingo + Trivia). */
  spent_by_game?: Record<'daily' | 'weekly' | 'monthly', { bingo: number; trivia: number }>
  pending: Partial<Record<'daily' | 'weekly' | 'monthly', number | null>> | null
  pending_effective_at: string | null
  self_excluded_until: string | null
  cooldown_hours: number
  exclusion_days: number[]
}

export const RG_PERIOD_LABELS: Record<'daily' | 'weekly' | 'monthly', string> = {
  daily: 'Diario',
  weekly: 'Semanal',
  monthly: 'Mensual'
}

export interface GlobalPlayerMetrics {
  config_changes: ConfigChangesSummary
  responsible_gaming: ResponsibleGamingSummary
  rooms: RoomsSummary
  near_wins: NearWinsSummary
  payouts: PayoutsSummary
  funnel: FunnelSummary
  channels: ChannelsSummary
  range: { from: string; to: string }
  summary: PlayerMetricsSummary
  top_players: PlayerMetricsRow[]
  attempts: PurchaseAttemptsSummary
  attempts_by_room: { room_id: string; room: string; attempts: number; users: number }[]
}

/** Texto legible de cada motivo de compra rechazada. */
export const PURCHASE_ATTEMPT_LABELS: Record<string, string> = {
  BINGO_CARD_INSUFFICIENT_BALANCE: 'Saldo insuficiente',
  BINGO_CARD_PRICE_CHANGED: 'El precio cambió',
  BINGO_CARD_DUPLICATE_PURCHASE: 'Compra duplicada',
  BINGO_CARD_SALES_CLOSED: 'Ventas cerradas',
  BINGO_CARD_SPECIAL_NOT_ALLOWED: 'Cartón dorado no permitido',
  BINGO_CARD_SPECIAL_EXCEED_COUNT: 'Más dorados que cartones',
  BINGO_CARD_SPECIAL_EXCEED_LIMIT: 'Tope de cartones dorados',
  BINGO_CARD_CUSTOM_NOT_ALLOWED: 'Personalizado no permitido',
  BINGO_CARD_CUSTOM_EXCEED_EVERY_X_LIMIT: 'Tope de personalizados',
  BINGO_SPENDING_LIMIT_EXCEEDED: 'Límite de gasto del jugador',
  BINGO_SELF_EXCLUDED: 'Jugador autoexcluido'
}

export const FUNNEL_SOURCE_LABELS: Record<string, string> = {
  lobby: 'Listado de salas',
  code: 'Código de sala',
  invitation: 'Invitación',
  notification: 'Notificación',
  direct: 'Directo / enlace'
}

export const CHANNEL_LABELS: Record<string, string> = {
  web: 'Web (escritorio)',
  mobile: 'Móvil',
  pos: 'Punto de venta',
  unknown: 'Sin dato (ventas anteriores)'
}

export const funnelSourceLabel = (s: string): string => FUNNEL_SOURCE_LABELS[s] ?? s
export const channelLabel = (c: string): string => CHANNEL_LABELS[c] ?? c

/** 3725 → «1 h 2 min»; 90 → «1 min 30 s»; 0 → «0 s». */
export function formatDuration(seconds: number | null | undefined): string {
  const s = Math.max(0, Math.floor(Number(seconds) || 0))
  if (s < 60) return `${s} s`
  const h = Math.floor(s / 3600)
  const m = Math.floor((s % 3600) / 60)
  if (h > 0) return `${h} h ${m} min`
  const rest = s % 60

  return rest > 0 ? `${m} min ${rest} s` : `${m} min`
}

export function purchaseAttemptLabel(code: string): string {
  return PURCHASE_ATTEMPT_LABELS[code] ?? code
}
