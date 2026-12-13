/** Sala tal como la lista el lobby (TriviaGameController::lobby). */
export interface LobbyRoom {
  id: string
  code: string
  title: string
  description: string | null
  category: string | null
  status: 'waiting' | 'playing'
  /** private: no sale en el lobby de los demás jugadores. */
  visibility?: 'public' | 'private'
  game_mode: 'free_for_all' | 'teams' | 'duel'
  max_players: number
  current_players: number
  question_count: number
  time_per_question: number
  created_at: string
  entry_fee: string | number
  entry_currency_symbol: string | null
  prize_amount: string | number
  prize_type: string | null
  prize_currency_symbol: string | null
}

export type FillTone = 'low' | 'medium' | 'high'

export const UNCATEGORIZED = 'Sin categoría'

const CATEGORY_ICONS: Record<string, string> = {
  Ciencias: '🔬', Ciencia: '🔬', Historia: '📜', Deportes: '⚽', Geografía: '🌍',
  Arte: '🎨', Música: '🎵', Tecnología: '💻', Cine: '🎬', Entretenimiento: '🎬',
  Literatura: '📚', Naturaleza: '🌿', Matemáticas: '🔢', Cultura: '🏛️'
}

export const GAME_MODES: Record<LobbyRoom['game_mode'], { icon: string; label: string }> = {
  free_for_all: { icon: '👤', label: 'Todos' },
  teams: { icon: '👥', label: 'Equipos' },
  duel: { icon: '⚔️', label: 'Duelo' }
}

export function categoryIcon(category: string | null): string {
  return category ? (CATEGORY_ICONS[category] ?? '🏷️') : '🎯'
}

/** Ocupación de la sala (0–100). */
export function fillPercent(room: Pick<LobbyRoom, 'current_players' | 'max_players'>): number {
  if (!room.max_players) return 0
  return Math.min(100, Math.round((room.current_players / room.max_players) * 100))
}

export function fillTone(percent: number): FillTone {
  if (percent >= 90) return 'high'
  if (percent >= 60) return 'medium'
  return 'low'
}

/** Monto sin decimales si es entero ("10"), con dos si no ("10.50"). */
function formatAmount(value: number, symbol: string | null): string {
  const amount = value % 1 === 0 ? value.toFixed(0) : value.toFixed(2)
  return `${symbol ?? ''} ${amount}`.trim()
}

export const hasFee = (room: Pick<LobbyRoom, 'entry_fee'>): boolean => Number(room.entry_fee) > 0
export const hasPrize = (room: Pick<LobbyRoom, 'prize_amount'>): boolean => Number(room.prize_amount) > 0

export function feeLabel(room: Pick<LobbyRoom, 'entry_fee' | 'entry_currency_symbol'>): string {
  return hasFee(room) ? formatAmount(Number(room.entry_fee), room.entry_currency_symbol) : 'Gratis'
}

export function prizeLabel(room: Pick<LobbyRoom, 'prize_amount' | 'prize_type' | 'prize_currency_symbol'>): string {
  if (!hasPrize(room)) return room.prize_type === 'accumulated' ? 'Acumulado' : '—'
  return formatAmount(Number(room.prize_amount), room.prize_currency_symbol)
}

/** Agrupa por categoría conservando el orden de aparición. */
export function groupByCategory(rooms: LobbyRoom[]): Array<{ name: string; rooms: LobbyRoom[] }> {
  const groups = new Map<string, LobbyRoom[]>()
  for (const room of rooms) {
    const name = room.category ?? UNCATEGORIZED
    groups.set(name, [...(groups.get(name) ?? []), room])
  }
  return [...groups].map(([name, grouped]) => ({ name, rooms: grouped }))
}
