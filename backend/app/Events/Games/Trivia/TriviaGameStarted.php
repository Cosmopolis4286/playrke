<?php

namespace App\Events\Games\Trivia;

use App\Events\Games\Trivia\Concerns\BroadcastsOnTriviaQueue;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Queue\SerializesModels;

class TriviaGameStarted implements ShouldBroadcast
{
    use BroadcastsOnTriviaQueue;
    use SerializesModels;

    public function __construct(
        public readonly string $roomId,
        public readonly string $roomCode,
        public readonly string $gameId,
        public readonly int $totalQuestions,
        public readonly int $timePerQuestion,
    ) {
    }

    public function broadcastAs() : string
    {
        return 'trivia.game.started';
    }

    public function broadcastOn() : PrivateChannel
    {
        return new PrivateChannel("trivia.room.{$this->roomId}");
    }

    public function broadcastWith() : array
    {
        return [
            'game_id' => $this->gameId,
            'room_code' => $this->roomCode,
            'total_questions' => $this->totalQuestions,
            'time_per_question' => $this->timePerQuestion,
        ];
    }
}
