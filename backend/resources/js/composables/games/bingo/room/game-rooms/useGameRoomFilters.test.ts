import { beforeEach, describe, expect, it, vi } from 'vitest'

const get = vi.fn()
vi.mock('@js/plugins/axios', () => ({
  default: { get: (...args: unknown[]) => get(...args) },
}))

import { useGameRoomFilters } from './useGameRoomFilters'

describe('useGameRoomFilters', () => {
  beforeEach(() => {
    get.mockReset()
  })

  it('entrega los resultados y limpia el estado de carga', async () => {
    const onResult = vi.fn()
    const response = {
      rooms: [{ id: 'room-1' }],
      pagination: { current_page: 1, last_page: 1 },
      kpis: {},
    }
    get.mockResolvedValue({ data: response })

    const filters = useGameRoomFilters(onResult)
    await filters.applyFilters()

    expect(get).toHaveBeenCalledWith('/bingo/game-rooms/filter-data', expect.objectContaining({
      params: expect.objectContaining({ page: 1, per_page: 24 }),
    }))
    expect(onResult).toHaveBeenCalledWith(response.rooms, response.pagination, response.kpis)
    expect(filters.loading.value).toBe(false)
    expect(filters.error.value).toBeNull()
  })

  it('expone un mensaje recuperable cuando falla la consulta', async () => {
    const onResult = vi.fn()
    get.mockRejectedValue(new Error('Network error'))

    const filters = useGameRoomFilters(onResult)
    await filters.applyFilters()

    expect(onResult).not.toHaveBeenCalled()
    expect(filters.loading.value).toBe(false)
    expect(filters.error.value).toContain('No pudimos cargar las salas')
  })

  it('restablecer filtros invalida la petición y limpia el error', () => {
    const filters = useGameRoomFilters(vi.fn())
    filters.error.value = 'Error anterior'
    filters.loading.value = true

    filters.resetFilters()

    expect(filters.loading.value).toBe(false)
    expect(filters.error.value).toBeNull()
    expect(filters.filters.value).toEqual({ dateFrom: null, dateTo: null, variant: null })
  })
})
