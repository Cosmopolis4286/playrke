<?php

declare(strict_types=1);

namespace App\Jobs\Games\Trivia;

use App\Events\Games\Trivia\TriviaAnswerResult;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Entrega a cada jugador, por su canal privado, el resultado de una pregunta
 * recién cerrada: acierto, puntos ganados y puntaje acumulado.
 *
 * Se envía al cerrar (no al responder) para no revelar la respuesta correcta
 * mientras otros jugadores siguen respondiendo. Corre en cola: con muchos
 * jugadores serían cientos de emisiones, y no deben frenar la petición del
 * último en responder.
 */
class BroadcastTriviaQuestionResults implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 30;

    public int $tries = 1;

    public function __construct(
        public readonly string $gameId,
        public readonly string $questionId,
        public readonly int $correctOptionIndex,
    ) {
        if ($queue = config('trivia.queue')) {
            $this->onQueue($queue);
        }
    }

    public function handle() : void
    {
        $pgsql = DB::connection('pgsql_trivia');

        $answers = $pgsql->table('trivia_answers')
            ->where('game_id', $this->gameId)
            ->where('question_id', $this->questionId)
            ->whereNull('deleted_at')
            ->get(['player_id', 'is_correct', 'points_earned']);

        if ($answers->isEmpty()) {
            return;
        }

        $scores = $pgsql->table('trivia_scores')
            ->where('game_id', $this->gameId)
            ->whereIn('player_id', $answers->pluck('player_id')->all())
            ->pluck('final_score', 'player_id');

        foreach ($answers as $answer) {
            try {
                broadcast(new TriviaAnswerResult(
                    playerId: (string) $answer->player_id,
                    gameId: $this->gameId,
                    questionId: $this->questionId,
                    isCorrect: (bool) $answer->is_correct,
                    pointsEarned: (int) $answer->points_earned,
                    correctOptionIndex: $this->correctOptionIndex,
                    currentScore: (int) ($scores[$answer->player_id] ?? 0),
                ));
            } catch (Throwable $e) {
                Log::warning('[BroadcastTriviaQuestionResults] broadcast falló: ' . $e->getMessage(), [
                    'game_id' => $this->gameId,
                    'player_id' => $answer->player_id,
                ]);
            }
        }
    }
}
