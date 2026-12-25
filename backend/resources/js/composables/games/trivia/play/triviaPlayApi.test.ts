import { afterEach, describe, expect, it, vi } from 'vitest'

vi.mock('@js/routes/triviaRoutes', () => ({ getRoute: () => '/x' }))

import { connectionType, triviaPlayApi } from './triviaPlayApi'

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

describe('getMyResult', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('pide el resultado propio de la pregunta por GET con su id codificado', async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, status: 200, json: async () => ({ success: true, is_correct: true }) })
    vi.stubGlobal('fetch', fetchMock)
    vi.stubGlobal('document', { querySelector: () => null })

    const res = await triviaPlayApi.getMyResult('g1', 'q 1')

    expect(fetchMock.mock.calls[0][0]).toBe('/x?question_id=q%201')
    expect(fetchMock.mock.calls[0][1].method).toBeUndefined()
    expect(res.ok).toBe(true)
    expect(res.data.is_correct).toBe(true)
  })

  it('devuelve el estado aunque el cuerpo no sea JSON', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false, status: 425, json: async () => { throw new Error('x') } }))
    vi.stubGlobal('document', { querySelector: () => null })

    const res = await triviaPlayApi.getMyResult('g1', 'q1')

    expect(res).toMatchObject({ ok: false, status: 425, data: { success: false } })
  })
})
