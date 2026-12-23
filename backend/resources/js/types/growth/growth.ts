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
  same_ip: number
  xp: number
  verified_pct: number
  deposit_pct: number
}

export interface ReferralOverview {
  range: { from: string; to: string }
  totals: ReferralStats & { share_of_registrations_pct: number }
  referrers: (ReferralStats & { username: string; suspicious: boolean })[]
}
