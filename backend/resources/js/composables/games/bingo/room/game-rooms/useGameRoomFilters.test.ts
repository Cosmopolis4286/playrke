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

  it('ignora una respuesta que llega después de restablecer los filtros', async () => {
    const onResult = vi.fn()
    let resolveRequest: ((value: { data: { rooms: never[]; pagination: { current_page: number; last_page: number }; kpis: object } }) => void) | undefined
    get.mockImplementation(() => new Promise(resolve => { resolveRequest = resolve }))

    const filters = useGameRoomFilters(onResult)
    const pendingRequest = filters.applyFilters()
    filters.resetFilters()
    resolveRequest?.({
      data: {
        rooms: [],
        pagination: { current_page: 1, last_page: 1 },
        kpis: {},
      },
    })
    await pendingRequest

    expect(onResult).not.toHaveBeenCalled()
    expect(filters.loading.value).toBe(false)
    expect(filters.error.value).toBeNull()
    expect(filters.filters.value).toEqual({ dateFrom: null, dateTo: null, variant: null })
  })
})
