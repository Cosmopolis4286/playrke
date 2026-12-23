export interface TelegramStatus {
  /** El bot está configurado en el servidor. */
  available: boolean
  bot_username: string | null
  linked: boolean
  enabled: boolean
  /** Telegram rechazó el envío (el usuario bloqueó o borró el bot). */
  blocked: boolean
  telegram_username: string | null
  linked_at: string | null
}

export interface TelegramLinkCode {
  success: boolean
  code: string
  deep_link: string
  expires_in: number
}
