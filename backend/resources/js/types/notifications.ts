export interface NotificationItem {
  readonly id: string
  readonly type: string
  readonly title: string
  readonly message: string
  readonly data: { url?: string } | null
  is_read: boolean
  readonly created_at: string
  readonly formatted_time: string
  readonly type_icon: string
}

export interface NotificationPage {
  data: NotificationItem[]
  has_more: boolean
  page: number
  unread_count: number
}

export interface NotificationPreferences {
  mutable_types: string[]
  muted_types: string[]
}
