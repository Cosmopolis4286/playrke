export interface SecurityEventRow {
  event: string
  label: string
  ip: string | null
  device: string | null
  is_new_ip: boolean
  at: string | null
  user_agent?: string | null
  metadata?: Record<string, unknown> | null
}

export interface ConsentRow {
  type: string
  action: string
  version: string | null
  source: string | null
  ip: string | null
  at: string | null
}

export interface AccountActivity {
  events: SecurityEventRow[]
  consents: ConsentRow[]
}

export interface UserSecurityDetail extends AccountActivity {
  user: { id: string; username: string; status: string }
}

export interface SecurityOverview {
  range: { from: string; to: string }
  logins: {
    ok: number
    failed: number
    users: number
    ips: number
    new_ip: number
    by_day: { day: string; ok: number; failed: number }[]
  }
  failed_by_ip: { ip: string; failures: number; accounts: number; last_at: string | null; suspicious: boolean }[]
  failed_by_account: { username: string; failures: number; ips: number; suspicious: boolean }[]
  credentials: { event: string; label: string; count: number }[]
  consent: {
    current_version: string | null
    users: number
    on_current: number
    pct_on_current: number
    accepted_in_range: number
    by_version: { version: string; users: number }[]
  }
}

export const CONSENT_SOURCE_LABELS: Record<string, string> = {
  banner: 'Aviso al iniciar',
  register: 'Registro',
  profile: 'Perfil',
  backfill: 'Histórico migrado'
}

export const DEVICE_LABELS: Record<string, string> = { web: 'Navegador', mobile: 'Móvil', other: 'Otro' }
