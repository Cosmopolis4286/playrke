<?php

namespace App\Domains\Games\Bingo\Events;

use App\Domains\Games\Bingo\Events\Concerns\BroadcastsOnBingoQueue;
use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Queue\SerializesModels;

/**
 * Reacción de un jugador en la sala (emoji de una lista cerrada).
 *
 * El canal de la sala es público: el evento NO lleva identidad del jugador,
 * solo el emoji. Quien lo emite pasó por un endpoint autorizado y con límite
 * de frecuencia (ver BingoReactionService).
 */
class BingoReaction implements ShouldBroadcast
{
    use BroadcastsOnBingoQueue;
    use SerializesModels;

    /** Lista cerrada: cualquier otro valor se rechaza antes de emitir. */
    public const ALLOWED = ['👏', '🎉', '🔥', '😮', '🍀', '😂'];

    public function __construct(
        public readonly int $roomId,
        public readonly string $emoji,
    ) {
    }

    public function broadcastAs() : string
    {
        return 'Reaction';
    }

    public function broadcastOn() : Channel
    {
        return new Channel("bingo.room.{$this->roomId}");
    }

    public function broadcastWith() : array
    {
        return ['room_id' => $this->roomId, 'emoji' => $this->emoji];
    }
}
