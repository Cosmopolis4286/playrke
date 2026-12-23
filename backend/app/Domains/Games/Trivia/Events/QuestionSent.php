<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Events;

use App\Domains\Games\Trivia\DTOs\QuestionDTO;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Evento de dominio: Pregunta Enviada.
 *
 * Se emite cuando una nueva pregunta está disponible para los jugadores.
 * Incluye temporizador para sincronización de tiempo de respuesta.
 */
class QuestionSent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly QuestionDTO $question,
        public readonly string $gameId,
        public readonly int $serverTimestamp,
    ) {
    }

    public function broadcastAs() : string
    {
        return 'trivia.question.sent';
    }

    public function broadcastOn() : array
    {
        return [
            new PrivateChannel('trivia.game.' . $this->gameId),
        ];
    }

    /**
     * Datos enviados a clientes (sin respuesta correcta).
     */
    public function broadcastWith() : array
    {
        return [
            'game_id' => $this->gameId,
            'question' => $this->question->forClient(),
            'server_timestamp' => $this->serverTimestamp,
            'time_limit_seconds' => $this->question->timeLimitSeconds,
        ];
    }
}
