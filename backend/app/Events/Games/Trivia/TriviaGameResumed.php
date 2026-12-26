<?php

namespace App\Events\Games\Trivia;

use App\Events\Games\Trivia\Concerns\BroadcastsOnTriviaQueue;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Queue\SerializesModels;

/**
 * Notifica que una partida pausada se reanudó. El cliente debe recalcular
 * su timer local — el servidor ya corrió server_timestamp_ms hacia
 * adelante por la duración de la pausa (ver TriviaPauseService::resume()),
 * así que el tiempo restante real de la pregunta activa es
 * `remaining_seconds`, no lo que el cliente tenía guardado antes de pausar.
 */
class TriviaGameResumed implements ShouldBroadcast
{
    use BroadcastsOnTriviaQueue;
    use SerializesModels;

    public function __construct(
        public readonly string $roomId,
        public readonly string $gameId,
        public readonly int $remainingSeconds,
        // Nuevo vencimiento (ms epoch del servidor) de la pregunta en curso,
        // ya corrido por la duración de la pausa. null si no hay pregunta.
        public readonly ?int $deadlineMs = null,
    ) {
    }

    public function broadcastAs() : string
    {
        return 'trivia.game.resumed';
    }

    public function broadcastOn() : PrivateChannel
    {
        return new PrivateChannel("trivia.room.{$this->roomId}");
    }

    public function broadcastWith() : array
    {
        return [
            'game_id' => $this->gameId,
            'remaining_seconds' => $this->remainingSeconds,
            'deadline_ms' => $this->deadlineMs,
            'server_timestamp' => (int) round(microtime(true) * 1000),
        ];
    }
}
