<?php

namespace App\Events\Games\Trivia;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

/**
 * Estado de batalla de UN jugador (energía y efectos propios), por su canal
 * privado. Nunca se envía por el canal de la sala: la energía y los efectos de
 * un jugador no son información pública. No incluye la respuesta correcta.
 */
class TriviaBattleStateUpdated implements ShouldBroadcastNow
{
    use SerializesModels;

    /**
     * @param list<array{type: string, from: int, until: int, value: int}> $effects
     */
    public function __construct(
        public readonly string $playerId,
        public readonly string $gameId,
        public readonly int $energy,
        public readonly array $effects,
        public readonly int $questionIndex,
        public readonly int $timeLimitMs,
    ) {
    }

    public function broadcastAs() : string
    {
        return 'trivia.battle.state';
    }

    public function broadcastOn() : PrivateChannel
    {
        return new PrivateChannel("trivia.player.{$this->playerId}");
    }

    public function broadcastWith() : array
    {
        return [
            'game_id' => $this->gameId,
            'energy' => $this->energy,
            'effects' => $this->effects,
            'question_index' => $this->questionIndex,
            'time_limit_ms' => $this->timeLimitMs,
        ];
    }
}
