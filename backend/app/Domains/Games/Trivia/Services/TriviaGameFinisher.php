<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Contracts\GameStateRepositoryInterface;
use App\Domains\Games\Trivia\DTOs\GameStateDTO;
use App\Domains\Games\Trivia\Events\GameFinished;
use App\Domains\Games\Trivia\Exceptions\Game\TriviaGameException;
use App\Domains\Games\Trivia\Models\TriviaGame;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Events\Games\Trivia\TriviaGameFinished;
use App\Jobs\Games\Trivia\FinalizeTriviaGame;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cierre de una partida de Trivia (ya con el lock tomado): ranking final, puntajes de equipo, reparto de premios,
 * sincronización de participantes y broadcasts de fin. Extraído de GameEngineService, que conserva el lock
 * (`finishGame`) y delega aquí.
 */
final class TriviaGameFinisher
{
    public function __construct(
        private readonly GameStateRepositoryInterface $stateRepository,
        private readonly PrizeDistributionService $prizeService,
        private readonly TeamScoreService $teamScoreService,
    ) {
    }

    public function finishLocked(string $gameId) : GameStateDTO
    {
        $state = $this->stateRepository->getState($gameId);

        if (! $state) {
            throw TriviaGameException::gameNotFound();
        }

        if ($state->isFinished()) {
            return $state;
        }

        // Redis pudo perder el estado terminado (expiró o se reconstruyó): la
        // BD es la fuente de verdad de que la partida ya se cerró.
        if (TriviaGame::whereKey($gameId)->value('status') === 'finished') {
            $finished = $state->withStatus('finished');
            $this->stateRepository->saveState($gameId, $finished);

            // Un cierre anterior pudo confirmar la BD y caer antes de repartir los premios: el reparto
            // es idempotente (FSM + idempotencyKey), así que reintentarlo no paga dos veces.
            $this->redistributePrizesAfterRecovery($gameId, $state);

            // Si el cierre anterior murió antes de avisar o de dar XP, se completa ahora (ambos pasos son idempotentes
            // o inocuos de repetir: los clientes solo vuelven a ver el final).
            $this->broadcastFinished($state->roomId, $gameId, $this->broadcastLeaderboardFromDatabase($gameId));
            $this->dispatchFinalize($gameId, $state->roomId);

            return $finished;
        }

        $finalState = $state->withStatus('finished');

        $game = TriviaGame::findOrFail($gameId);
        $room = TriviaRoom::findOrFail($state->roomId);

        // ── 1. Construir leaderboard final desde PostgreSQL (trivia_scores + trivia_answers) ──
        $finalRanks = $this->buildFinalLeaderboard($gameId, $state->roomId, $state->totalQuestions);

        // ── 2. Persistir el cierre en BD (una sola transacción) ─────────────
        // Partida, scores, participantes y sala se confirman juntos: si algo falla no queda un cierre a
        // medias y el siguiente intento (job, trivia:auto-finish-stale-games) puede volver a cerrarla.
        // El estado «finished» de Redis se guarda DESPUÉS del commit: guardarlo antes dejaba la partida
        // atascada (isFinished() cortaba los reintentos aunque la BD siguiera abierta).
        DB::connection('pgsql_trivia')->transaction(function() use ($game, $finalRanks, $state, $gameId) {
            $game->finish($finalRanks);

            // Puntajes y participantes en pocas consultas (antes ~3 por jugador, y el job podía agotar su tiempo).
            app(TriviaFinalResultsWriter::class)->write($gameId, $state->roomId, $finalRanks);

            TriviaRoom::where('id', $state->roomId)->update([
                'status' => 'closed',
                'ended_at' => now(),
            ]);
        });

        // Cierre confirmado en BD: recién ahora Redis lo marca como terminado.
        $this->stateRepository->saveState($gameId, $finalState);

        // ── 4. Scores de equipos (modos teams / duel) ───────────────────────
        $teamLeaderboard = [];
        if ($room->usesTeams()) {
            try {
                $teamLeaderboard = $this->teamScoreService->calculateTeamScores($state->roomId);
            } catch (Throwable $e) {
                Log::warning('[GameEngine] Error calculando team scores: ' . $e->getMessage());
            }
        }

        // ── 6. Distribuir premios ───────────────────────────────────────────
        $prizeResults = [];

        try {
            $prizeResults = $this->prizeService->distribute($state->roomId, $finalRanks);
        } catch (Throwable $e) {
            Log::error('[GameEngine] Error distribuyendo premios', [
                'game_id' => $gameId,
                'room_id' => $state->roomId,
                'error' => $e->getMessage(),
            ]);
        }

        // ── 8. Construir leaderboard para broadcast ─────────────────────────
        $broadcastLeaderboard = array_map(fn ($rank) => [
            'player_id' => $rank['playerId'],
            'position' => $rank['position'],
            'score' => $rank['totalScore'],
            'name' => '',   // el frontend resuelve nombre desde la lista de jugadores
        ], array_slice($finalRanks, 0, 10));

        $winners = array_slice(array_column($finalRanks, 'playerId'), 0, 3);
        $statistics = [
            'total_players' => count($state->playerIds),
            'total_questions' => $state->totalQuestions,
            'duration_seconds' => time() - ($state->startTime ?? time()),
            'average_score' => array_sum(array_map(fn ($r) => $r['totalScore'], $finalRanks))
                                  / max(1, count($finalRanks)),
            'prizes_paid' => count($prizeResults),
            'teams' => $teamLeaderboard,
        ];

        // ── 9. Eventos ──────────────────────────────────────────────────────
        $finalLeaderboard = new \App\Domains\Games\Trivia\DTOs\LeaderboardDTO(
            gameId: $gameId,
            scores: array_map(fn ($rank) => \App\Domains\Games\Trivia\DTOs\ScoreDTO::fromArray([
                'player_id' => $rank['playerId'],
                'game_id' => $gameId,
                'total_score' => $rank['totalScore'],
                'correct_answers' => $rank['correctAnswers'],
                'wrong_answers' => $rank['wrongAnswers'],
                'average_response_time_ms' => $rank['avgTimeMs'],
                'position' => $rank['position'],
                'max_streak' => $rank['maxStreak'],
            ]), $finalRanks),
            totalPlayers: count($finalRanks),
            updatedAt: time(),
            isFinal: true,
        );

        event(new GameFinished(
            gameState: $finalState,
            finalLeaderboard: $finalLeaderboard,
            winners: $winners,
            statistics: $statistics,
        ));

        $this->broadcastFinished($state->roomId, $gameId, $broadcastLeaderboard);

        // ── 10. Ratings de habilidad, XP y logros: aparte, para no retrasar ni tumbar el cierre ──
        $this->dispatchFinalize($gameId, $state->roomId);

        return $finalState;
    }

    /**
     * Otorga XP y evalúa logros para cada participante de la partida.
     * position === 1 se considera victoria (ver TriviaScore::is_winner, misma regla).
     *
     * @param array<int, array{playerId: string, position: int}> $finalRanks
     */
    /** @param list<array<string, mixed>> $leaderboard */
    private function broadcastFinished(string $roomId, string $gameId, array $leaderboard) : void
    {
        try {
            broadcast(new TriviaGameFinished(roomId: $roomId, gameId: $gameId, leaderboard: $leaderboard));
        } catch (Throwable $e) {
            Log::warning('[GameEngine] broadcast TriviaGameFinished falló: ' . $e->getMessage());
        }
    }

    /** @return list<array{player_id: string, position: int, score: int, name: string}> */
    private function broadcastLeaderboardFromDatabase(string $gameId) : array
    {
        return DB::connection('pgsql_trivia')->table('trivia_scores')->where('game_id', $gameId)->whereNull('deleted_at')
            ->whereNotNull('position')->orderBy('position')->limit(10)->get(['player_id', 'position', 'final_score'])
            ->map(fn ($r) => ['player_id' => (string) $r->player_id, 'position' => (int) $r->position, 'score' => (int) $r->final_score, 'name' => ''])->all();
    }

    /**
     * Construye el ranking final a partir de los datos reales en PostgreSQL
     * (trivia_scores + trivia_answers), ya que el gameplay real
     * (TriviaAnswerController) persiste ahí y no en el leaderboard de Redis.
     *
     * Orden anti-fraude: respuestas correctas desc → tiempo promedio asc →
     * racha máxima desc → inscripción más temprana asc (desempate final).
     * El último criterio existe solo para hacer el orden determinístico
     * cuando los tres primeros coinciden exactamente (posible con pocas
     * preguntas) — sin él, `usort()` no garantiza el mismo orden entre
     * ejecuciones para elementos "iguales", y PrizeDistributionService
     * paga por posición de array (`$finalRanks[$payout['rank'] - 1]`), así
     * que un orden no determinístico podía repartir el premio de 2°/3°
     * lugar de forma arbitraria entre jugadores con métricas idénticas.
     *
     * @return array<int, array{playerId: string, position: int, totalScore: int,
     *   correctAnswers: int, wrongAnswers: int, avgTimeMs: float, totalQuestions: int,
     *   totalResponseTimeMs: int, maxStreak: int}>
     */
    private function buildFinalLeaderboard(string $gameId, string $roomId, int $defaultTotalQuestions) : array
    {
        $scores = DB::connection('pgsql_trivia')
            ->table('trivia_scores')
            ->where('game_id', $gameId)
            ->get();

        if ($scores->isEmpty()) {
            return [];
        }

        // Rachas máximas calculadas desde el historial de respuestas, ordenado cronológicamente.
        // Se recorre en streaming (jugador y orden cronológico): las N×preguntas filas no caben en memoria a la vez.
        $maxStreaks = [];
        $currentPlayer = null;
        $streak = 0;
        foreach (DB::connection('pgsql_trivia')->table('trivia_answers')->where('game_id', $gameId)->whereNull('deleted_at')
            ->orderBy('player_id')->orderBy('created_at')->select(['player_id', 'is_correct'])->cursor() as $answer) {
            if ($answer->player_id !== $currentPlayer) {
                $currentPlayer = $answer->player_id;
                $streak = 0;
            }
            $streak = $answer->is_correct ? $streak + 1 : 0;
            $maxStreaks[$currentPlayer] = max($maxStreaks[$currentPlayer] ?? 0, $streak);
        }

        // registered_at por jugador — único criterio de desempate final.
        $registeredAt = DB::connection('pgsql_trivia')
            ->table('trivia_participants')
            ->where('room_id', $roomId)
            ->pluck('registered_at', 'user_id');

        $ranked = $scores->map(function($row) use ($maxStreaks, $registeredAt, $defaultTotalQuestions) {
            $correctAnswers = (int) $row->correct_answers;
            $wrongAnswers = (int) $row->wrong_answers;
            $totalAnswered = $correctAnswers + $wrongAnswers;

            return [
                'playerId' => $row->player_id,
                'totalScore' => (int) $row->final_score,
                'correctAnswers' => $correctAnswers,
                'wrongAnswers' => $wrongAnswers,
                'avgTimeMs' => (float) $row->average_response_time_ms,
                'totalQuestions' => $totalAnswered > 0 ? $totalAnswered : $defaultTotalQuestions,
                'totalResponseTimeMs' => (int) round($row->average_response_time_ms * max(1, $totalAnswered)),
                'maxStreak' => $maxStreaks[$row->player_id] ?? (int) $row->max_streak,
                'registeredAt' => $registeredAt[$row->player_id] ?? null,
            ];
        })->all();

        // El ranking sigue la puntuación que el jugador ve en pantalla (aciertos, rapidez, rachas y
        // habilidades); aciertos, tiempo medio y racha solo desempatan. Ordenar por aciertos dejaba al
        // primero del marcador en vivo sin el premio.
        usort($ranked, function($a, $b) {
            if ($b['totalScore'] !== $a['totalScore']) {
                return $b['totalScore'] <=> $a['totalScore'];
            }
            if ($b['correctAnswers'] !== $a['correctAnswers']) {
                return $b['correctAnswers'] <=> $a['correctAnswers'];
            }
            if ($a['avgTimeMs'] !== $b['avgTimeMs']) {
                return $a['avgTimeMs'] <=> $b['avgTimeMs'];
            }
            if ($b['maxStreak'] !== $a['maxStreak']) {
                return $b['maxStreak'] <=> $a['maxStreak'];
            }

            // Empate real en los 3 criterios de habilidad: desempata quien
            // se inscribió primero (dato ya disponible, no depende de azar).
            return ($a['registeredAt'] ?? '') <=> ($b['registeredAt'] ?? '');
        });

        return array_map(function($rank, $index) {
            unset($rank['registeredAt']);
            $rank['position'] = $index + 1;

            return $rank;
        }, $ranked, array_keys($ranked));
    }

    private function dispatchFinalize(string $gameId, string $roomId) : void
    {
        try {
            FinalizeTriviaGame::dispatch($gameId, $roomId);
        } catch (Throwable $e) {
            Log::warning('[GameEngine] No se pudo encolar el cierre posterior (ratings/XP): ' . $e->getMessage(), ['game_id' => $gameId]);
        }
    }

    /**
     * Reintenta el reparto de premios de una partida que la BD ya da por cerrada pero cuyo cierre
     * se interrumpió antes de pagar (ver finishGameLocked). Idempotente y nunca lanza.
     */
    private function redistributePrizesAfterRecovery(string $gameId, GameStateDTO $state) : void
    {
        try {
            $finalRanks = $this->buildFinalLeaderboard($gameId, $state->roomId, $state->totalQuestions);
            $this->prizeService->distribute($state->roomId, $finalRanks);
        } catch (Throwable $e) {
            Log::warning('[GameEngine] No se pudo reintentar el reparto de premios', [
                'game_id' => $gameId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
