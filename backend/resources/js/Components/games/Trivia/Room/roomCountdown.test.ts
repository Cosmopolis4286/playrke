import { describe, expect, it } from 'vitest'
import { formatCountdown, formatStartLabel } from './roomCountdown'

describe('formatCountdown', () => {
  it('avisa que ya inicia cuando se acabó el tiempo', () => {
    expect(formatCountdown(0)).toBe('Iniciando…')
    expect(formatCountdown(-5)).toBe('Iniciando…')
  })

  it('muestra minutos:segundos con ceros a la izquierda', () => {
    expect(formatCountdown(5)).toBe('0:05')
    expect(formatCountdown(125)).toBe('2:05')
    expect(formatCountdown(3599)).toBe('59:59')
  })

  it('muestra horas y minutos desde la primera hora', () => {
    expect(formatCountdown(3600)).toBe('1 h 0 min')
    expect(formatCountdown(9000)).toBe('2 h 30 min')
  })
})

describe('formatStartLabel', () => {
  it('incluye día y hora', () => {
    const label = formatStartLabel('2026-12-05T20:30:00Z', 'es-VE')
    expect(label).toMatch(/\d/)
    expect(label.length).toBeGreaterThan(5)
  })
})
