<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Events;

use App\Domains\Games\Trivia\DTOs\AnswerResultDTO;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Evento de dominio: Respuesta Enviada.
 *
 * Se dispara cuando un jugador envía una respuesta.
 * Emite a todos para actualizar leaderboard en tiempo real.
 */
class AnswerSubmitted implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly AnswerResultDTO $result,
    ) {
    }

    public function broadcastAs() : string
    {
        return 'trivia.answer.submitted';
    }

    public function broadcastOn() : array
    {
        return [
            new PrivateChannel('trivia.game.' . $this->result->gameId),
            // Canal privado para el jugador específico (con respuesta correcta)
            new PrivateChannel('trivia.player.' . $this->result->playerId),
        ];
    }

    /**
     * Datos para broadcast público (sin revelar respuesta correcta).
     */
    public function broadcastWith() : array
    {
        return $this->result->forBroadcast();
    }

    /**
     * Datos para el jugador que respondió.
     */
    public function forPlayer() : array
    {
        return $this->result->forPlayer();
    }
}
