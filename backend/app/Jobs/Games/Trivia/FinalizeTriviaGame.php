<?php

declare(strict_types=1);

namespace App\Jobs\Games\Trivia;

use App\Domains\Games\Trivia\Services\SkillRatingService;
use App\Domains\Games\Trivia\Services\TriviaIntegrityService;
use App\Models\GameParticipation;
use App\Models\User;
use App\Services\Games\GameCompletionService;
use App\Services\User\UserLevelService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lo que sigue al cierre de una partida y no debe retrasarlo: ratings de habilidad y XP/logros por jugador.
 *
 * Los premios y el aviso «partida terminada» ya salieron antes. Es idempotente: el reintento (o un segundo
 * cierre por recuperación) no suma dos veces el rating ni repite la participación de nadie.
 */
class FinalizeTriviaGame implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public int $timeout = 300;

    public int $tries = 3;

    public function __construct(public readonly string $gameId, public readonly string $roomId)
    {
        if ($queue = config('trivia.queue')) {
            $this->onQueue($queue);
        }
    }

    public function handle(SkillRatingService $ratings, GameCompletionService $completion, UserLevelService $levels) : void
    {
        $ranks = $this->ranks();
        if ($ranks === []) {
            return;
        }

        // Idempotente por partida en base de datos (trivia_rating_applications): si falla, el reintento lo aplica.
        try {
            $ratings->updateAfterGame($ranks, $this->gameId);
        } catch (Throwable $e) {
            Log::warning('[Trivia:Finalize] Error actualizando skill ratings: ' . $e->getMessage(), ['game_id' => $this->gameId]);
        }

        $this->reportParticipation($ranks, $completion, $levels);

        // Indicios para revisión humana; nunca falla el cierre (el servicio atrapa sus errores).
        app(TriviaIntegrityService::class)->analyze($this->gameId);
    }

    /** @return list<array{playerId: string, position: int, correctAnswers: int, totalQuestions: int, avgTimeMs: float}> */
    private function ranks() : array
    {
        return DB::connection('pgsql_trivia')->table('trivia_scores')
            ->where('game_id', $this->gameId)->whereNull('deleted_at')->whereNotNull('position')->orderBy('position')
            ->get(['player_id', 'position', 'correct_answers', 'wrong_answers', 'total_questions', 'average_response_time_ms'])
            ->map(fn ($r) => [
                'playerId' => (string) $r->player_id,
                'position' => (int) $r->position,
                'correctAnswers' => (int) $r->correct_answers,
                'totalQuestions' => (int) $r->total_questions,
                'avgTimeMs' => (float) $r->average_response_time_ms,
            ])->all();
    }

    /** @param list<array<string, mixed>> $ranks */
    private function reportParticipation(array $ranks, GameCompletionService $completion, UserLevelService $levels) : void
    {
        $xpForPlaying = $levels->calculateXpReward('game_played');
        $xpForWinning = $levels->calculateXpReward('game_won');

        $done = GameParticipation::query()->where(['game' => GameParticipation::GAME_TRIVIA, 'room_id' => $this->roomId])
            ->pluck('user_id')->map(fn ($id) => (string) $id)->flip()->all();

        foreach (array_chunk($ranks, 200) as $chunk) {
            $users = User::query()->whereIn('id', array_column($chunk, 'playerId'))->get()->keyBy(fn (User $u) => (string) $u->id);

            foreach ($chunk as $rank) {
                $user = $users[(string) $rank['playerId']] ?? null;
                if (! $user || isset($done[(string) $user->id])) {
                    continue;
                }

                $won = (int) $rank['position'] === 1;

                try {
                    $completion->reportParticipation(user: $user, game: GameParticipation::GAME_TRIVIA, won: $won, xp: $won ? $xpForWinning : $xpForPlaying, roomId: $this->roomId);
                } catch (Throwable $e) {
                    // Un jugador con error no detiene al resto; el reintento retoma solo a quien falta.
                    Log::warning('[Trivia:Finalize] Error al otorgar XP/logros: ' . $e->getMessage(), ['game_id' => $this->gameId, 'user_id' => (string) $user->id]);
                }
            }
        }
    }
}
