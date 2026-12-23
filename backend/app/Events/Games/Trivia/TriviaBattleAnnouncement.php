<?php

namespace App\Events\Games\Trivia;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

/**
 * Anuncio público de los ataques de la ronda (quién apuntó a quién y si
 * funcionó). No incluye energía, costos ni habilidades defensivas o de apoyo.
 */
class TriviaBattleAnnouncement implements ShouldBroadcastNow
{
    use SerializesModels;

    /**
     * @param list<array{actor_id: string, target_id: ?string, ability: string, label: string, outcome: ?string}> $attacks
     */
    public function __construct(
        public readonly string $roomId,
        public readonly string $gameId,
        public readonly int $questionIndex,
        public readonly array $attacks,
    ) {
    }

    public function broadcastAs() : string
    {
        return 'trivia.battle.announcement';
    }

    public function broadcastOn() : PrivateChannel
    {
        return new PrivateChannel("trivia.room.{$this->roomId}");
    }

    public function broadcastWith() : array
    {
        return [
            'game_id' => $this->gameId,
            'question_index' => $this->questionIndex,
            'attacks' => $this->attacks,
        ];
    }
}
