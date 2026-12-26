<?php

namespace App\Domains\Games\Bingo\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

/**
 * Estado del presentador en una sala con sorteo en vivo (draw_pacing = HOST):
 * pausa/reanudación y avisos de texto ("¡Va la línea!") hacia los jugadores.
 * Es informativo: el sorteo en sí viaja por BingoNumberCalled.
 */
class BingoPresenterUpdated implements ShouldBroadcastNow
{
    use SerializesModels;

    /**
     * @param string      $status  'live' | 'paused' | 'auto' (el presentador no respondió y el servidor retomó el ritmo)
     * @param string|null $message Aviso libre del presentador (máx. 140 caracteres).
     */
    public function __construct(
        public readonly int $roomId,
        public readonly string $status,
        public readonly ?string $message = null,
        /**
         * null = sin cambio en la transmisión; '' = la transmisión se quitó;
         * URL = nueva transmisión (ya convertida a la URL de incrustación).
         */
        public readonly ?string $stream = null,
    ) {
    }

    public function broadcastAs() : string
    {
        return 'BingoPresenterUpdated';
    }

    public function broadcastOn() : Channel
    {
        return new Channel("bingo.room.{$this->roomId}");
    }

    public function broadcastWith() : array
    {
        return array_filter([
            'status' => $this->status,
            'message' => $this->message,
            'stream' => $this->stream,
        ], fn ($v) => $v !== null);
    }
}
