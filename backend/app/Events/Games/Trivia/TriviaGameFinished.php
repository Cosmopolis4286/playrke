<?php

namespace App\Events\Games\Trivia;

use App\Events\Games\Trivia\Concerns\BroadcastsOnTriviaQueue;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Queue\SerializesModels;

class TriviaGameFinished implements ShouldBroadcast
{
    use BroadcastsOnTriviaQueue;
    use SerializesModels;

    public function __construct(
        public readonly string $roomId,
        public readonly string $gameId,
        public readonly array $leaderboard, // [{player_id, name, score, position}]
    ) {
    }

    public function broadcastAs() : string
    {
        return 'trivia.game.finished';
    }

    public function broadcastOn() : PrivateChannel
    {
        return new PrivateChannel("trivia.room.{$this->roomId}");
    }

    public function broadcastWith() : array
    {
        return [
            'game_id' => $this->gameId,
            'leaderboard' => $this->leaderboard,
        ];
    }
}
