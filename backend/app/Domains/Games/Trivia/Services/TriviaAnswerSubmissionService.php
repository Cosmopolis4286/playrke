<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Contracts\GameEngineInterface;
use App\Domains\Games\Trivia\Contracts\GameStateRepositoryInterface;
use App\Enums\Games\Common\AntiCheatSignalType;
use App\Enums\Games\Common\GameSlug;
use App\Models\BaseModel;
use App\Services\Games\AntiCheatService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Recibe una respuesta de un jugador durante la partida: valida inscripción, pregunta activa y plazo con el reloj del
 * servidor, puntúa, guarda respuesta y puntaje en una transacción y dispara el cierre anticipado si todos respondieron.
 * Extraído de TriviaAnswerController::store, que ahora solo valida el formato y traduce el resultado a HTTP.
 *
 * Devuelve siempre ['http' => int, 'body' => array]: nunca lanza por reglas de negocio.
 */
final class TriviaAnswerSubmissionService
{
    public function __construct(
        private readonly GameStateRepositoryInterface $stateRepository,
        private readonly GameEngineInterface $gameEngine,
        private readonly AntiCheatService $antiCheat,
        private readonly TriviaPowerUpService $powerUps,
        private readonly TriviaBattleService $battle,
    ) {
    }

    /**
     * @param array{question_id: string, selected_option_index: int, response_time_ms: int, client_id: ?string, network_type: ?string, blur_count: ?int, hidden_ms: ?int, ip: ?string, user_agent: ?string} $in
     *
     * @return array{http: int, body: array<string, mixed>}
     */
    public function submit(string $gameId, string $userId, array $in) : array
    {
        $pgsql = DB::connection('pgsql_trivia');
        $questionId = (string) $in['question_id'];

        // ── 1. Obtener estado del juego desde Redis ───────────────────────────
        $gameState = $this->stateRepository->getState($gameId);
        if (! $gameState || ! $gameState->isActive()) {
            return $this->fail(422, 'Juego no activo.');
        }

        // ── 2-4. Inscripción, pregunta activa y doble respuesta ───────────────
        $gate = $this->openQuestionFor($pgsql, $gameState, $gameId, $userId, $questionId);
        if (isset($gate['fail'])) {
            return $gate['fail'];
        }
        $questionData = $gate['question'];

        // ── 5. Plazo, bot gate y puntos ───────────────────────────────────────
        $eval = $this->evaluate($gameState, $gameId, $userId, $questionId, $questionData, (int) $in['selected_option_index']);
        if (isset($eval['fail'])) {
            return $eval['fail'];
        }

        // ── 6. Persistir respuesta ────────────────────────────────────────────
        $duplicate = $this->persist($pgsql, $gameState, $gameId, $userId, $questionId, $in, $eval);
        if ($duplicate !== null) {
            return $duplicate;
        }

        return $this->afterPersist($gameId, $userId, $questionId, $eval);
    }

    /** Efectos posteriores al guardado: contador, power-up, energía de Battle y cierre anticipado si todos respondieron. */
    private function afterPersist(string $gameId, string $userId, string $questionId, array $eval) : array
    {
        $answeredCount = TriviaAnswerCounter::record($gameId, $questionId);

        // El consumo lógico del power-up ocurre solo después de que la respuesta
        // y el score quedaron persistidos. Un 409 o fallo de DB retorna antes.
        if ($eval['doublePointsActive']) {
            $this->powerUps->clearDoublePointsFlag($gameId, $userId, $questionId);
        }

        // Trivia Battle: la respuesta ya está guardada; ahora se acredita la
        // energía (idempotente por pregunta, un fallo no afecta a la respuesta).
        if ($eval['isBattle']) {
            $this->battle->rewardAnswer($gameId, $userId, $questionId, $eval['isCorrect']);
        }

        // El resultado (acierto, puntos, respuesta correcta) NO se devuelve aquí:
        // revelarlo antes de cerrar la pregunta permitiría pasarle la respuesta
        // a quien aún no responde. Cada jugador lo pide al cerrarse la pregunta (GET .../my-result).

        // Cierre anticipado: todos respondieron → revelación. closeQuestion() anuncia la respuesta correcta a la sala y
        // programa la siguiente pregunta tras la fase de revelación.
        try {
            $this->gameEngine->closeQuestionIfEveryoneAnswered($gameId, $questionId);
        } catch (Throwable $e) {
            Log::error('[TriviaAnswerController] Error cerrando la pregunta', [
                'game_id' => $gameId,
                'error' => $e->getMessage(),
            ]);
        }

        return [
            'http' => 200,
            'body' => [
                'success' => true,
                'question_id' => $questionId,
                'accepted' => true,
                'is_late' => $eval['isLate'],
                // Cuántos llevan respondida la pregunta (solo el número, sin opciones): se muestra «respondieron N de M»
                // sin un broadcast por respuesta. Datos aproximados del contador de caché; nulos si no hay.
                'answered_count' => $answeredCount,
                'players' => TriviaAnswerCounter::expectedPlayers($gameId),
            ],
        ];
    }

    /**
     * Tiempo real server-side (no se confía en response_time_ms del cliente), efectos de power-ups y Battle, bot gate
     * y puntos.
     *
     * @return array<string, mixed>|array{fail: array{http: int, body: array}}
     */
    private function evaluate(object $gameState, string $gameId, string $userId, string $questionId, array $questionData, int $selectedOptionIndex) : array
    {
        $correctOptionIndex = (int) ($questionData['correct_answer'] ?? $questionData['correct_option_index'] ?? 0);
        $timeLimitMs = (int) ($questionData['time_limit_seconds'] ?? 20) * 1000;

        // Power-up "tiempo extra": bonus individual, solo para ESTE jugador
        // en esta pregunta — no afecta el timer visual de los demás ni el
        // job de avance automático (ver TriviaPowerUpService::activateExtraTime).
        $effectiveTimeLimitMs = $timeLimitMs + $this->powerUps->extraTimeBonusMs($gameId, $userId, $questionId);

        // Trivia Battle: efectos de habilidades vigentes para ESTE jugador
        // (Reloj recorta su plazo). En salas clásicas queda vacío.
        $isBattle = $this->battle->isBattleRoom($gameState->roomId);
        $battleEffects = $isBattle ? $this->battle->activeEffects($gameId, $userId, $gameState->currentQuestionIndex) : [];
        $effectiveTimeLimitMs = $this->battle->effectiveTimeLimitMs($effectiveTimeLimitMs, $battleEffects);
        $battleModifiers = $this->battle->scoreModifiers($battleEffects);

        // Fuente de verdad: server_timestamp_ms persistido por GameEngineService::sendNextQuestion. Se limita a
        // $effectiveTimeLimitMs (no $timeLimitMs) para no rechazar por "tiempo excedido" a un jugador con tiempo extra.
        $serverTimestampMs = (float) ($questionData['server_timestamp_ms'] ?? 0);

        // Sin marca de tiempo generada por el servidor no podemos validar el plazo
        // de forma segura. No convertir un estado incompleto en una respuesta válida.
        if ($serverTimestampMs <= 0) {
            Log::warning('[TriviaAnswerController] Falta server_timestamp_ms en la pregunta activa.', [
                'game_id' => $gameId,
                'question_id' => $questionId,
            ]);

            return ['fail' => $this->fail(422, 'No se puede validar el tiempo de esta pregunta. Intenta reconectar.')];
        }

        // Conservar el tiempo real para decidir si la respuesta llegó tarde. Solo
        // el valor persistido se limita al plazo, para que no afecte métricas.
        try {
            $timing = TriviaAnswerTiming::calculate(
                $serverTimestampMs,
                microtime(true) * 1000,
                $effectiveTimeLimitMs,
            );
        } catch (InvalidArgumentException $e) {
            Log::warning('[TriviaAnswerController] Timestamp inválido para la pregunta activa.', [
                'game_id' => $gameId,
                'question_id' => $questionId,
                'error' => $e->getMessage(),
            ]);

            return ['fail' => $this->fail(422, 'No se puede validar el tiempo de esta pregunta. Intenta reconectar.')];
        }

        $isPastDeadline = $timing['is_late'];
        $responseTimeMs = $timing['response_time_ms'];

        // Bot gate: ningún humano responde en menos del mínimo configurado.
        if ($responseTimeMs < (int) config('anticheat.trivia.min_human_response_ms', 300)) {
            $this->antiCheat->flag(
                userId: $userId,
                game: GameSlug::TRIVIA,
                signal: AntiCheatSignalType::INSTANT_RESPONSE,
                gameId: $gameId,
                metadata: ['question_id' => $questionId, 'response_time_ms' => $responseTimeMs],
            );

            return ['fail' => $this->fail(422, 'Velocidad de respuesta sospechosa.')];
        }

        // Una respuesta recibida después del plazo se registra como tardía aunque
        // el cliente haya enviado una opción válida. Nunca concede puntos.
        $isLate = $selectedOptionIndex === -1 || $isPastDeadline;
        $isCorrect = ! $isLate && $selectedOptionIndex === $correctOptionIndex;

        // Leer sin borrar: si el insert/score falla o la request es duplicada,
        // el power-up debe seguir disponible para el primer guardado válido.
        // Se limpia después de confirmar la transacción, incluso si respondió mal.
        $doublePointsActive = $this->powerUps->hasDoublePointsFlag($gameId, $userId, $questionId);

        $points = TriviaAnswerScorer::score(
            isCorrect: $isCorrect,
            responseTimeMs: $responseTimeMs,
            effectiveTimeLimitMs: $effectiveTimeLimitMs,
            doublePoints: $doublePointsActive || $battleModifiers['double_points'],
            penaltyPercent: $battleModifiers['penalty_percent'],
        )['points'];

        return [
            'selected' => $selectedOptionIndex,
            'isLate' => $isLate,
            'isCorrect' => $isCorrect,
            'points' => $points,
            'responseTimeMs' => $responseTimeMs,
            'timing' => $timing,
            'doublePointsActive' => $doublePointsActive,
            'isBattle' => $isBattle,
        ];
    }

    /** @return array{http: int, body: array<string, mixed>} */
    private function fail(int $http, string $message, array $extra = []) : array
    {
        return ['http' => $http, 'body' => ['success' => false, 'message' => $message] + $extra];
    }

    /**
     * La BD es la fuente de verdad de quién puede responder (Redis puede conservar jugadores que ya salieron), la
     * pregunta debe ser la activa y estar abierta, y no se responde dos veces.
     *
     * @return array{question: array}|array{fail: array{http: int, body: array}}
     */
    private function openQuestionFor(object $pgsql, object $gameState, string $gameId, string $userId, string $questionId) : array
    {
        // Registered/confirmed participants are valid here because the
        // current start flow does not transition them to "playing".
        // Exclude terminal states so eliminated/winner records cannot answer.
        $isActiveParticipant = $pgsql->table('trivia_participants')
            ->where('room_id', $gameState->roomId)
            ->where('user_id', $userId)
            ->whereNull('deleted_at')
            ->whereIn('status', ['registered', 'confirmed', 'playing'])
            ->exists();

        if (! $isActiveParticipant) {
            return ['fail' => $this->fail(404, 'No estás inscrito activamente en esta partida.')];
        }

        $questionData = $this->stateRepository->getCurrentQuestion($gameId);
        if (! $questionData) {
            return ['fail' => $this->fail(422, 'No hay pregunta activa en este momento.')];
        }

        // Verificar que el question_id enviado coincide con la pregunta activa
        $activeQuestionId = (string) ($questionData['question_id'] ?? $questionData['id'] ?? '');
        if ($questionId !== $activeQuestionId) {
            return ['fail' => $this->fail(422, 'Pregunta no activa.')];
        }

        // Pregunta cerrada (fase de revelación): la respuesta correcta ya se
        // anunció a la sala, aceptar respuestas ahora sería regalarla.
        if (! empty($questionData['closed_at_ms'])) {
            return ['fail' => $this->fail(409, 'La pregunta ya cerró.', ['question_id' => $questionId])];
        }

        $alreadyAnswered = $pgsql->table('trivia_answers')
            ->where('game_id', $gameId)
            ->where('player_id', $userId)
            ->where('question_id', $questionId)
            ->exists();

        if ($alreadyAnswered) {
            return ['fail' => $this->fail(409, 'Ya respondiste esta pregunta.')];
        }

        return ['question' => $questionData];
    }

    /**
     * Respuesta y score se confirman juntos. La restricción única de (game_id, player_id, question_id) es la última
     * defensa ante dos requests simultáneas que pasen el chequeo previo. null = guardada; array = duplicada (409).
     *
     * @return array{http: int, body: array}|null
     */
    private function persist(object $pgsql, object $gameState, string $gameId, string $userId, string $questionId, array $in, array $eval) : ?array
    {
        try {
            $pgsql->transaction(function() use ($pgsql, $gameState, $gameId, $userId, $questionId, $in, $eval) : void {
                // Serialize answer/score writes for the same player. Locking the
                // participant row also covers the first score insert, when no
                // trivia_scores row exists yet to lock.
                $pgsql->table('trivia_participants')
                    ->where('room_id', $gameState->roomId)
                    ->where('user_id', $userId)
                    ->whereNull('deleted_at')
                    ->whereIn('status', ['registered', 'confirmed', 'playing'])
                    ->lockForUpdate()
                    ->first();

                $pgsql->table('trivia_answers')->insert([
                    'id' => BaseModel::generateSnowflakeId(), // trivia_*.id es varchar(20): un ULID (26) no cabe
                    'game_id' => $gameId,
                    'player_id' => $userId,
                    'question_id' => $questionId,
                    'selected_option_index' => $eval['isLate'] ? -1 : $eval['selected'],
                    'is_correct' => $eval['isCorrect'],
                    'points_earned' => $eval['points'],
                    'response_time_ms' => $eval['responseTimeMs'],
                    'is_late' => $eval['isLate'],
                    'client_id' => $in['client_id'] ?? null,
                    'ip_hash' => TriviaIntegrityService::networkHash($in['ip'] ?? null),
                    'device' => TriviaClientContext::device($in['user_agent'] ?? null),
                    'network_type' => TriviaClientContext::networkType($in['network_type'] ?? null),
                    'client_response_ms' => (int) $in['response_time_ms'],
                    'blur_count' => isset($in['blur_count']) ? (int) $in['blur_count'] : null,
                    'hidden_ms' => isset($in['hidden_ms']) ? (int) $in['hidden_ms'] : null,
                    'net_delay_ms' => TriviaClientContext::netDelayMs((int) $eval['timing']['elapsed_ms'], (int) $in['response_time_ms']),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $this->upsertScore($pgsql, $gameId, $userId, $eval['isCorrect'], $eval['points'], $eval['responseTimeMs']);
            });
        } catch (QueryException $e) {
            // PostgreSQL unique_violation: otra request ya guardó la respuesta.
            // La transacción también revierte cualquier cambio parcial en el score.
            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
            if ($sqlState === '23505') {
                return $this->fail(409, 'Ya respondiste esta pregunta.');
            }

            throw $e;
        }

        return null;
    }

    private function upsertScore(
        object $pgsql,
        string $gameId,
        string $userId,
        bool $isCorrect,
        int $points,
        int $responseTimeMs = 0,
    ) : void {
        $existing = $pgsql->table('trivia_scores')
            ->where('game_id', $gameId)
            ->where('player_id', $userId)
            ->lockForUpdate()
            ->first();

        if ($existing) {
            $answered = $existing->correct_answers + $existing->wrong_answers + 1;
            $avgTime = (int) round(
                (($existing->average_response_time_ms ?? 0) * ($answered - 1) + $responseTimeMs) / $answered,
            );

            $pgsql->table('trivia_scores')
                ->where('game_id', $gameId)
                ->where('player_id', $userId)
                ->update([
                    'final_score' => $existing->final_score + $points,
                    'correct_answers' => $existing->correct_answers + ($isCorrect ? 1 : 0),
                    'wrong_answers' => $existing->wrong_answers + ($isCorrect ? 0 : 1),
                    'average_response_time_ms' => $avgTime,
                    'updated_at' => now(),
                ]);
        } else {
            $pgsql->table('trivia_scores')->insert([
                'id' => BaseModel::generateSnowflakeId(), // trivia_*.id es varchar(20): un ULID (26) no cabe
                'game_id' => $gameId,
                'player_id' => $userId,
                'final_score' => $points,
                'correct_answers' => $isCorrect ? 1 : 0,
                'wrong_answers' => $isCorrect ? 0 : 1,
                'average_response_time_ms' => $responseTimeMs,
                'max_streak' => 0,
                'total_questions' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
