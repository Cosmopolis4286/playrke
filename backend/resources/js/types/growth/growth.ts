export interface AcquisitionRow {
  key: string
  registrations: number
  verified: number
  depositors: number
  conversion_pct: number
  deposits_usd: number
  spend?: number
  cost_per_registration?: number | null
  cost_per_depositor?: number | null
}

export interface AcquisitionCampaignRow extends AcquisitionRow {
  source: string
  campaign: string
  spend: number
}

export interface AcquisitionOverview {
  range: { from: string; to: string }
  totals: { registrations: number; depositors: number; conversion_pct: number; untracked: number; spend: number }
  by_source: AcquisitionRow[]
  by_campaign: AcquisitionCampaignRow[]
  by_device: AcquisitionRow[]
  by_country: AcquisitionRow[]
}

export interface AcquisitionCostRow {
  id: string
  source: string
  campaign: string | null
  spent_on: string
  amount_usd: number
  note: string | null
}

export interface NewAcquisitionCost {
  source: string
  campaign?: string
  spent_on: string
  amount_usd: number
  note?: string
}

export interface DepositFunnel {
  range: { from: string; to: string }
  wallet_deposits: {
    created: number
    detected: number
    credited: number
    expired: number
    rejected: number
    manual_review: number
    amount_usd: number
    avg_minutes_to_credit: number
    conversion_pct: number
    by_day: { day: string; created: number; credited: number }[]
  }
  product_orders: {
    created: number
    detected: number
    confirmed: number
    credited: number
    expired: number
    failed: number
    mismatched: number
    amount_usd: number
    conversion_pct: number
  }
  first_deposit: {
    registered: number
    verified: number
    deposited: number
    within_day: number
    within_week: number
    avg_hours: number
    conversion_pct: number
  }
}

export interface WalletLiabilityCurrency {
  currency: string
  latest: {
    date: string
    wallets: number
    wallets_with_balance: number
    balance: number
    bonus: number
    pending_debt: number
    held: number
  }
  change: number
  change_pct: number | null
  days: { date: string; balance: number; bonus: number; held: number; wallets_with_balance: number }[]
}

export interface WalletLiability {
  range: { from: string; to: string }
  series: WalletLiabilityCurrency[]
}

export interface SlaStats {
  avg_hours: number | null
  median_hours: number | null
  p90_hours: number | null
  within_sla_pct: number | null
  pending_now: number
  oldest_pending_hours: number | null
  rejected: number
}

export interface ReviewSla {
  range: { from: string; to: string }
  sla_hours: number
  kyc: SlaStats & {
    submitted: number
    approved: number
    rejection_codes: { code: string; label: string; count: number }[]
  }
  movements: (SlaStats & {
    type: string
    label: string
    resolved: number
    rejection_codes: { code: string; label: string; count: number }[]
  })[]
}

export interface RetentionPoint {
  eligible: number
  retained: number
  pct: number | null
}

export interface RetentionCohort {
  week_start: string
  size: number
  d1: RetentionPoint
  d7: RetentionPoint
  d30: RetentionPoint
}

export interface RetentionOverview {
  range: { from: string; to: string }
  totals: { d1: number | null; d7: number | null; d30: number | null }
  cohorts: RetentionCohort[]
  activity: {
    dau: number
    wau: number
    mau: number
    stickiness_pct: number | null
    first_day: string | null
    by_day: { day: string; users: number }[]
  }
}

export interface ReferralStats {
  referred: number
  verified: number
  depositors: number
  rewarded: number
  revoked: number
  under_review: number
  same_ip: number
  xp: number
  verified_pct: number
  deposit_pct: number
}

export interface ReferralAwardRow {
  id: string
  referrer: string | null
  referred: string | null
  xp: number
  status: 'granted' | 'pending_review' | 'rejected' | 'revoked'
  ip: string | null
  reason: string | null
  created_at: string
}

export interface ReferralAwardPage {
  data: ReferralAwardRow[]
  has_more: boolean
  pending_review: number
}

export interface ReferralOverview {
  range: { from: string; to: string }
  pending_review: number
  by_day: { day: string; referred: number; verified: number }[]
  totals: ReferralStats & { share_of_registrations_pct: number; avg_verify_minutes: number | null; avg_deposit_hours: number | null }
  referrers: (ReferralStats & { username: string; suspicious: boolean })[]
}

export interface NotificationStats {
  sent: number
  read: number
  unread: number
  read_pct: number | null
  avg_minutes_to_read: number | null
}

export interface TelegramDelivery {
  linked_users: number
  link_pct: number | null
  enabled_users: number
  blocked_users: number
  sent: number
  failed: number
  blocked: number
  delivery_pct: number | null
  by_type: { type: string; sent: number; failed: number; blocked: number }[]
}

export interface NotificationBacklog {
  unread_total: number
  unread_older_30d: number
  muted_by_type: { type: string; users: number }[]
}

export interface NotificationOverview {
  backlog?: NotificationBacklog
  range: { from: string; to: string }
  telegram: TelegramDelivery
  totals: NotificationStats
  by_type: (NotificationStats & { type: string })[]
  by_day: { day: string; sent: number; read: number }[]
  first_day: string | null
}

export interface MarketplaceOutcomes {
  range: { from: string; to: string }
  listings: {
    created: number
    by_status: Record<string, number>
    sold_pct: number | null
    expired_pct: number | null
    avg_hours_to_sell: number | null
  }
  orders: { total: number; by_status: Record<string, number> }
  health: { overdue_escrows: number; stale_orders: number; expired_still_active: number }
  trades: { currency: string; trades: number; volume: number; fees: number }[]
  escrows: {
    total: number
    by_status: Record<string, number>
    disputed: number
    dispute_pct: number | null
    resolutions: Record<string, number>
    avg_hours_to_resolve: number | null
  }
}

export interface AntiCheatOutcomes {
  range: { from: string; to: string }
  flags: {
    total: number
    users: number
    triggered_suspension: number
    by_signal: { signal: string; label: string; flags: number; users: number; suspensions: number }[]
    by_game: { game: string; flags: number; users: number }[]
  }
  suspensions: {
    created: number
    active_now: number
    by_origin: Record<string, number>
    resolved: number
    avg_hours_to_resolve: number | null
    outcomes: { code: string; label: string; count: number }[]
    false_positive_pct: number | null
  }
}

export interface AchievementOutcomeRow {
  code: string
  name: string
  category: string
  xp_reward: number
  is_active: boolean
  is_hidden: boolean
  unlocked: number
  unlocked_in_range: number
  unlocked_pct: number | null
}

export interface AchievementOutcomes {
  range: { from: string; to: string }
  players: number
  totals: {
    defined: number
    unlocked_in_range: number
    xp_granted_in_range: number
    users_with_any: number
    never_unlocked: number
    unseen_backlog: number
  }
  achievements: AchievementOutcomeRow[]
  by_day: { day: string; unlocked: number }[]
}

export interface MissionOutcomeRow {
  code: string
  name: string
  requirement_type: string
  target: number
  xp_reward: number
  is_active: boolean
  started: number
  completed: number
  completion_pct: number | null
  players: number
  avg_minutes_to_complete: number | null
  xp_granted: number
}

export interface MissionOutcomes {
  range: { from: string; to: string }
  totals: { completed: number; xp_granted: number; players: number }
  missions: MissionOutcomeRow[]
  by_day: { day: string; started: number; completed: number }[]
}

export interface XpOutcomes {
  range: { from: string; to: string }
  totals: { players_with_level: number; xp_granted: number; xp_reverted: number; max_level_reached: number }
  levels: { level: number; players: number }[]
  by_source: { source: string; granted: number; reverted: number; movements: number }[]
  by_day: { day: string; xp: number }[]
  top_grants: { username: string; amount: number; source: string; reason: string | null; at: string }[]
}

export interface XpHistory {
  username: string
  level: number
  total_xp: number
  transactions: { amount: number; source: string; reason: string | null; total_after: number; level_after: number; at: string | null }[]
}

export interface RankingOutcomes {
  skill: {
    rated: number
    ranked: number
    top_rating: number
    min_games: number
    tiers: { tier: string; players: number; avg_rating: number }[]
    applications_by_day: { day: string; games: number }[]
  }
  trivia: { ranked_players: number; min_games: number }
  stop: { players_with_stats: number; ranked_players: number; min_games: number }
  winners_week: { events: number; players: number }
  caches: { name: string; cached: boolean }[]
}

export interface DeliveryOutcomes {
  by_type: { channel: 'mail' | 'push'; type: string; sent: number; failed: number; expired: number; delivery_pct: number | null }[]
  mail_by_day: { day: string; sent: number; failed: number }[]
  top_domains: { domain: string; sent: number }[]
  push: { configured: boolean; subscriptions: number; users: number }
  queue: { failed_jobs: number; oldest_failed_at: string | null; pending_jobs: number; failed_alert_threshold: number }
  config: { mailer: string; warnings: string[] }
}

export interface TextSafetyOverview {
  generated_at: string
  usernames: { total: number; non_compliant: number; non_compliant_pct: number; sample: string[] }
  normalized_by_day: { date: string; normalized: number }[]
  limits: Record<string, number>
  notification_data_string_max: number
}

export interface ExportsOverview {
  generated_at: string
  by_type: { type: string; format: 'csv' | 'pdf'; exports: number; rows: number; avg_ms: number; max_ms: number; truncated: number; failed: number; pending: number }[]
  by_user: { username: string; exports: number; rows: number }[]
  recent: { at: string | null; username: string | null; type: string; format: string; status: string; rows: number; duration_ms: number; filters: string[] }[]
  throttled_by_day: { date: string; blocked: number }[]
  limits: { per_minute: number; per_hour: number; max_rows: number; sync_max_rows: number }
}

export interface SearchOverview {
  generated_at: string
  by_day: { date: string; slow: number; throttled: number; per_page_clamped: number; filters_dropped: number }[]
  totals: { slow: number; throttled: number; per_page_clamped: number; filters_dropped: number }
  config: { mode: 'prefijo' | 'contiene'; min_length: number; max_length: number; max_per_page: number; per_minute: number; slow_ms: number }
}

export interface RedisMemory {
  used_mb: number
  max_mb: number | null
  percent: number | null
  keys: number | null
}

export interface PerformanceOverview {
  generated_at: string
  by_day: { date: string; hits: number; misses: number; stale_served: number; external_failures: number; hit_rate: number | null }[]
  totals: { hits: number; misses: number; hit_rate: number | null; stale_served: number; external_failures: number }
  redis: { default: RedisMemory | null; cache: RedisMemory | null }
  config: { badge_seconds: number; fail_backoff_seconds: number; sample_every: number; warn_percent: number; separate_cache_instance: boolean }
}

export interface BingoLiveOps {
  generated_at: string
  by_day: { date: string; starts: number; avg_delay_seconds: number | null; max_delay_seconds: number; over_15s: number; over_60s: number; sale_replays: number }[]
  now: { live_rooms: number; starting_in_15_min: number; draw_workers: number; draw_mode: string; at_risk: boolean }
  alert_after_seconds: number
}

export interface BingoLeagueRow {
  position: number
  username: string
  rooms_played: number
  rooms_won: number
  cards: number
  is_me: boolean
}

export interface BingoLeague {
  week_starts_at: string
  top: BingoLeagueRow[]
  me: { rooms_played: number; rooms_won: number; cards: number; streak_days: number }
}
