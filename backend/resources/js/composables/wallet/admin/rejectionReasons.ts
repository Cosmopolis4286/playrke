/**
 * Motivos de rechazo de movimientos de billetera. El texto es lo que recibe el jugador;
 * el código se guarda para métricas (mismos códigos que WalletMovement::REJECTION_CODES).
 */
export interface RejectionReason {
  code: string
  text: string
}

const COMMON: RejectionReason[] = [{ code: 'incomplete_info', text: 'Información incompleta o inconsistente' }]

const DEPOSIT: RejectionReason[] = [
  { code: 'payment_not_received', text: 'Pago no recibido en la cuenta destino' },
  { code: 'amount_mismatch', text: 'El monto no coincide con el comprobante' },
  { code: 'receipt_unreadable', text: 'Comprobante ilegible' },
  { code: 'receipt_duplicate', text: 'Comprobante duplicado o ya utilizado' }
]

const WITHDRAWAL: RejectionReason[] = [
  { code: 'wrong_bank_data', text: 'Datos bancarios incorrectos' },
  { code: 'not_account_owner', text: 'La cuenta destino no pertenece al titular' },
  { code: 'kyc_pending', text: 'Verificación de identidad (KYC) pendiente' }
]

/** Motivos rápidos según el tipo de movimiento. */
export function reasonsForType(type: string): RejectionReason[] {
  if (type === 'DEPOSIT') return [...DEPOSIT, ...COMMON]
  if (type === 'WITHDRAWAL') return [...WITHDRAWAL, ...COMMON]

  return COMMON
}

/** Todos los motivos, para el rechazo en lote (mezcla de tipos). */
export const ALL_REASONS: RejectionReason[] = [...DEPOSIT, ...WITHDRAWAL, ...COMMON]

/**
 * Deduce el código a partir del mensaje: si contiene el texto de un motivo rápido, ese
 * código; si el admin lo reescribió por completo, 'other'.
 */
export function inferRejectionCode(message: string, type: string): string {
  const text = message.toLowerCase()

  return reasonsForType(type).find(r => text.includes(r.text.toLowerCase()))?.code ?? 'other'
}
