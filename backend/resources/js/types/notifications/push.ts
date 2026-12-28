export interface PushStatus {
  available: boolean
  public_key: string | null
  devices: number
}

export interface EmailPreference {
  enabled: boolean
  verified: boolean
}
