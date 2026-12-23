<?php

namespace App\Domains\Games\Bingo\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

/** El presentador deshizo la última bola (se equivocó al cantarla): los clientes la quitan del tablero. */
class BingoNumberUndone implements ShouldBroadcastNow
{
    use SerializesModels;

    public function __construct(
        public readonly int $number,
        public readonly int $roomId,
        /** Cuántas bolas quedan cantadas en la ronda tras deshacer. */
        public readonly int $remaining,
    ) {
    }

    public function broadcastAs() : string
    {
        return 'BingoNumberUndone';
    }

    public function broadcastOn() : Channel
    {
        return new Channel("bingo.room.{$this->roomId}");
    }

    public function broadcastWith() : array
    {
        return ['number' => $this->number, 'remaining' => $this->remaining];
    }
}
