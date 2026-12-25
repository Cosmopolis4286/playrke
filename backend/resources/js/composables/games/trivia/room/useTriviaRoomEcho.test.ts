import { beforeEach, describe, expect, it, vi } from 'vitest'

const handlers: Record<string, (data: any) => void> = {}
const channel = {
  listen: vi.fn((event: string, fn: (data: any) => void) => { handlers[event] = fn; return channel })
}
const echo = { private: vi.fn(() => channel), leave: vi.fn(), connector: {} }

vi.mock('@js/plugins/echo', () => ({ getEchoInstance: () => echo }))

import { useTriviaRoomEcho } from './useTriviaRoomEcho'

function setup() {
  const onPlayerJoined = vi.fn()
  const onPlayerLeft = vi.fn()
  const onPlayersOverflow = vi.fn()
  const onGameStarted = vi.fn()
  const room = useTriviaRoomEcho({ roomId: 'r1', roomCode: 'ABC', onPlayerJoined, onPlayerLeft, onPlayersOverflow, onGameStarted })
  room.subscribe()
  return { onPlayerJoined, onPlayersOverflow }
}

describe('useTriviaRoomEcho', () => {
  beforeEach(() => {
    Object.keys(handlers).forEach((k) => delete handlers[k])
  })

  it('un aviso de entradas juntadas agrega a todos los jugadores', () => {
    const { onPlayerJoined, onPlayersOverflow } = setup()

    handlers['.trivia.players.joined']({
      players: [{ id: 'a', name: 'Ana' }, { id: 'b', name: 'Beto', teamId: 't1' }],
      overflow: 0,
      current_player_count: 7
    })

    expect(onPlayerJoined).toHaveBeenCalledTimes(2)
    expect(onPlayerJoined.mock.calls[1][0]).toMatchObject({ id: 'b', name: 'Beto', roomCode: 'ABC', teamId: 't1' })
    expect(onPlayersOverflow).not.toHaveBeenCalled()
  })

  it('si no caben todos, avisa para recargar la lista completa', () => {
    const { onPlayerJoined, onPlayersOverflow } = setup()

    handlers['.trivia.players.joined']({ players: [{ id: 'a', name: 'Ana' }], overflow: 25, current_player_count: 100 })

    expect(onPlayerJoined).toHaveBeenCalledTimes(1)
    expect(onPlayersOverflow).toHaveBeenCalledTimes(1)
  })

  it('el aviso individual de entrada sigue funcionando', () => {
    const { onPlayerJoined } = setup()

    handlers['.trivia.player.joined']({ player: { id: 'z', name: 'Zoe' }, current_player_count: 1 })

    expect(onPlayerJoined).toHaveBeenCalledWith(expect.objectContaining({ id: 'z', name: 'Zoe' }))
  })
})
