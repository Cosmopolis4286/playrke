import { afterEach, describe, expect, it, vi } from 'vitest'

vi.mock('@js/routes/triviaRoutes', () => ({ getRoute: () => '/x' }))

import { connectionType } from './triviaPlayApi'

describe('connectionType', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('devuelve el tipo de conexión si el navegador lo expone', () => {
    vi.stubGlobal('navigator', { connection: { effectiveType: '3g' } })
    expect(connectionType()).toBe('3g')
  })

  it('devuelve undefined si el navegador no lo expone (Safari, Firefox)', () => {
    vi.stubGlobal('navigator', {})
    expect(connectionType()).toBeUndefined()
  })
})
