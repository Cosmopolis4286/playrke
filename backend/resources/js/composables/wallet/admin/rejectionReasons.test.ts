import { describe, expect, it } from 'vitest'
import { ALL_REASONS, inferRejectionCode, reasonsForType } from './rejectionReasons'

describe('motivos de rechazo de movimientos', () => {
  it('deduce el código del motivo rápido usado', () => {
    expect(inferRejectionCode('Comprobante ilegible', 'DEPOSIT')).toBe('receipt_unreadable')
    expect(inferRejectionCode('Datos bancarios incorrectos. Reintente', 'WITHDRAWAL')).toBe('wrong_bank_data')
  })

  it('usa other si el texto fue reescrito o el motivo no corresponde al tipo', () => {
    expect(inferRejectionCode('No pudimos validar tu pago', 'DEPOSIT')).toBe('other')
    expect(inferRejectionCode('Comprobante ilegible', 'WITHDRAWAL')).toBe('other')
  })

  it('ofrece motivos distintos por tipo y todos en el lote', () => {
    expect(reasonsForType('DEPOSIT').length).toBeGreaterThan(reasonsForType('OTHER').length)
    expect(ALL_REASONS.map(r => r.code)).toContain('kyc_pending')
  })
})
