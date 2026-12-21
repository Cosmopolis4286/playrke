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

export interface RoomFunnelMetrics {
  funnel: FunnelSummary
  channels: ChannelsSummary
}

export interface GlobalPlayerMetrics {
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
  BINGO_CARD_CUSTOM_EXCEED_EVERY_X_LIMIT: 'Tope de personalizados'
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

export function purchaseAttemptLabel(code: string): string {
  return PURCHASE_ATTEMPT_LABELS[code] ?? code
}
