<?php

namespace App\Events\Games\Trivia;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

/**
 * Entradas a la sala de espera juntadas en un solo aviso (ver TriviaJoinBroadcaster). Trae como mucho `MAX_PLAYERS`
 * jugadores; si entraron más, `overflow` dice cuántos faltan y el cliente recarga la lista por HTTP.
 */
class TriviaPlayersJoined implements ShouldBroadcastNow
{
    use SerializesModels;

    /** Tope por aviso: Reverb corta los mensajes a 10 KB. */
    public const MAX_PLAYERS = 80;

    /**
     * @param list<array{id: string, name: string, teamId: ?string}> $players
     */
    public function __construct(
        public readonly string $roomId,
        public readonly array $players,
        public readonly int $overflow,
        public readonly int $currentPlayerCount,
    ) {
    }

    public function broadcastAs() : string
    {
        return 'trivia.players.joined';
    }

    public function broadcastOn() : PrivateChannel
    {
        return new PrivateChannel("trivia.room.{$this->roomId}");
    }

    public function broadcastWith() : array
    {
        return [
            'players' => $this->players,
            'overflow' => $this->overflow,
            'current_player_count' => $this->currentPlayerCount,
        ];
    }
}
