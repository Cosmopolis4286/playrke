<?php

namespace App\Events\Games\Trivia;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

/**
 * Pista de Trivia Battle: opciones incorrectas que se ocultan a UN jugador, por
 * su canal privado. Solo viajan índices incorrectos; nunca la respuesta correcta.
 */
class TriviaBattleHint implements ShouldBroadcastNow
{
    use SerializesModels;

    /**
     * @param list<int> $hiddenIndexes
     */
    public function __construct(
        public readonly string $playerId,
        public readonly string $gameId,
        public readonly string $questionId,
        public readonly array $hiddenIndexes,
    ) {
    }

    public function broadcastAs() : string
    {
        return 'trivia.battle.hint';
    }

    public function broadcastOn() : PrivateChannel
    {
        return new PrivateChannel("trivia.player.{$this->playerId}");
    }

    public function broadcastWith() : array
    {
        return [
            'game_id' => $this->gameId,
            'question_id' => $this->questionId,
            'hidden_indexes' => $this->hiddenIndexes,
        ];
    }
}
