<?php

namespace App\Events\Games\Trivia;

use App\Events\Games\Trivia\Concerns\BroadcastsOnTriviaQueue;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Queue\SerializesModels;

class TriviaQuestionSent implements ShouldBroadcast
{
    use BroadcastsOnTriviaQueue;
    use SerializesModels;

    public readonly int $serverTimestamp;

    public function __construct(
        public readonly string $roomId,
        public readonly string $gameId,
        public readonly int $questionIndex,
        public readonly int $totalQuestions,
        public readonly array $question,
    ) {
        // Timestamp en milisegundos — el frontend lo usa para calcular el tiempo
        // transcurrido desde que el servidor envió la pregunta (lag de red).
        $this->serverTimestamp = (int) round(microtime(true) * 1000);
    }

    public function broadcastAs() : string
    {
        return 'trivia.question.sent';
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
            'total_questions' => $this->totalQuestions,
            'question' => $this->question,
            // Hora del servidor al PUBLICAR (no al crear el aviso): el cliente la usa para sincronizar su reloj, y con la cola hay un retraso entre ambos momentos.
            'server_timestamp' => (int) round(microtime(true) * 1000),
        ];
    }
}
