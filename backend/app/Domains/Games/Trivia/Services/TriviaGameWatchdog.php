<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Contracts\GameStateRepositoryInterface;
use App\Domains\Games\Trivia\Models\TriviaGame;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Red de seguridad del ciclo de una partida.
 *
 * El avance (cerrar la pregunta por tiempo, revelar, pasar a la siguiente) depende de jobs con retraso en
 * la cola y de un estado en Redis. Si el worker cae, la cola se atrasa o Redis se reinicia, la partida se
 * queda parada hasta que `trivia:auto-finish-stale-games` la termina a los 5 min con puntajes parciales.
 * Este vigilante la retoma a los pocos segundos de pasar el momento previsto:
 *
 *  - pregunta abierta fuera de plazo       → se cierra (revelación);
 *  - pregunta revelada hace demasiado      → se envía la siguiente (o se termina);
 *  - partida sin estado en Redis           → se reconstruye desde la BD y se termina con los puntajes reales.
 *
 * Todas las operaciones son idempotentes (guardas por pregunta y locks), así que coincidir con el job
 * normal no duplica nada.
 */
final class TriviaGameWatchdog
{
    /** Margen sobre el momento previsto antes de intervenir: deja trabajar primero al job normal. */
    public const GRACE_MS = 15_000;

    /** Una partida sin estado en Redis se recupera solo pasado este tiempo desde que empezó. */
    public const MISSING_STATE_AFTER_SECONDS = 120;

    public function __construct(
        private readonly GameStateRepositoryInterface $stateRepository,
        private readonly GameEngineService $engine,
    ) {
    }

    /** @return array{closed: int, advanced: int, recovered: int, errors: int} */
    public function sweep() : array
    {
        $result = ['closed' => 0, 'advanced' => 0, 'recovered' => 0, 'errors' => 0];

        foreach (TriviaGame::where('status', 'playing')->get(['id', 'started_at', 'created_at']) as $game) {
            $gameId = (string) $game->id;

            try {
                $outcome = $this->check($gameId, $game->started_at ?? $game->created_at);
                if ($outcome !== null) {
                    $result[$outcome]++;
                }
            } catch (Throwable $e) {
                $result['errors']++;
                Log::error('[TriviaWatchdog] Error al retomar la partida', ['game_id' => $gameId, 'error' => $e->getMessage()]);
            }
        }

        return $result;
    }

    /** @return 'closed'|'advanced'|'recovered'|null */
    private function check(string $gameId, mixed $startedAt) : ?string
    {
        $state = $this->stateRepository->getState($gameId);

        if (! $state) {
            $age = $startedAt ? now()->diffInSeconds($startedAt, true) : self::MISSING_STATE_AFTER_SECONDS + 1;
            if ($age <= self::MISSING_STATE_AFTER_SECONDS) {
                return null;
            }

            Log::warning('[TriviaWatchdog] Partida sin estado en Redis: se termina con los puntajes de la BD', ['game_id' => $gameId]);
            $this->engine->finishGameFromDatabase($gameId);

            return 'recovered';
        }

        // En pausa (o ya terminada) no se toca: la reanudación reprograma el ciclo.
        if (! $state->isActive()) {
            return null;
        }

        $current = $this->stateRepository->getCurrentQuestion($gameId);
        $questionId = (string) ($current['question_id'] ?? $current['id'] ?? '');
        if (! $current || $questionId === '') {
            return null;
        }

        $nowMs = microtime(true) * 1000;

        if (empty($current['closed_at_ms'])) {
            $startedMs = (float) ($current['server_timestamp_ms'] ?? 0);
            // Sin marca de inicio no se puede juzgar el plazo.
            if ($startedMs <= 0) {
                return null;
            }

            $deadlineMs = $startedMs
                + ((int) ($current['time_limit_seconds'] ?? 0)) * 1000
                + TriviaPowerUpService::EXTRA_TIME_BONUS_MS
                + self::GRACE_MS;

            if ($nowMs <= $deadlineMs) {
                return null;
            }

            return $this->engine->closeQuestion($gameId, $questionId, 'watchdog') ? 'closed' : null;
        }

        $revealMs = max(0, (int) config('trivia.game.reveal_seconds', 4)) * 1000;
        if ($nowMs <= (float) $current['closed_at_ms'] + $revealMs + self::GRACE_MS) {
            return null;
        }

        return $this->engine->sendNextQuestion($gameId, $questionId) !== null || $this->isFinishedNow($gameId) ? 'advanced' : null;
    }

    private function isFinishedNow(string $gameId) : bool
    {
        return TriviaGame::whereKey($gameId)->value('status') === 'finished';
    }
}
