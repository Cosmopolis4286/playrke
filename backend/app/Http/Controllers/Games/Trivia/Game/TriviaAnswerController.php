<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Trivia\Game;

use App\Domains\Games\Trivia\Contracts\GameEngineInterface;
use App\Domains\Games\Trivia\Contracts\GameStateRepositoryInterface;
use App\Domains\Games\Trivia\Services\TriviaAnswerCounter;
use App\Domains\Games\Trivia\Services\TriviaAnswerScorer;
use App\Domains\Games\Trivia\Services\TriviaAnswerTiming;
use App\Domains\Games\Trivia\Services\TriviaBattleService;
use App\Domains\Games\Trivia\Services\TriviaClientContext;
use App\Domains\Games\Trivia\Services\TriviaIntegrityService;
use App\Domains\Games\Trivia\Services\TriviaPowerUpService;
use App\Enums\Games\Common\AntiCheatSignalType;
use App\Enums\Games\Common\GameSlug;
use App\Http\Controllers\Controller;
use App\Models\BaseModel;
use App\Services\Games\AntiCheatService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Recibe y valida las respuestas de los jugadores durante una partida activa.
 * Ruta: POST /trivia-game/game/{gameId}/answer
 *
 * Lógica de avance automático:
 *   Después de guardar la respuesta se comprueba si todos los jugadores del juego
 *   ya respondieron la pregunta actual. Si sí → se envía la siguiente pregunta
 *   (o se finaliza el juego si era la última).
 *   Esto elimina la necesidad de un botón manual "Siguiente pregunta".
 */
final class TriviaAnswerController extends Controller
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
     * Resultado propio de la pregunta recién cerrada. Cada cliente lo pide al recibir el cierre (con un pequeño desfase):
     * emitirlo jugador por jugador eran hasta 1000 envíos seguidos por pregunta en un solo job.
     * Solo sirve la pregunta activa ya cerrada: antes del cierre revelaría la respuesta correcta.
     */
    public function result(Request $request, string $gameId) : JsonResponse
    {
        $request->validate(['question_id' => ['required', 'string', 'max:40']]);

        $gameState = $this->stateRepository->getState($gameId);
        $userId = (string) Auth::id();
        $pgsql = DB::connection('pgsql_trivia');

        $enrolled = $gameState && $pgsql->table('trivia_participants')
            ->where('room_id', $gameState->roomId)->where('user_id', $userId)
            ->whereNull('deleted_at')->whereIn('status', ['registered', 'confirmed', 'playing', 'eliminated', 'winner'])
            ->exists();
        if (! $enrolled) {
            return response()->json(['success' => false, 'message' => 'Partida no encontrada.'], 404);
        }

        $questionId = (string) $request->input('question_id');
        $question = $this->stateRepository->getCurrentQuestion($gameId);
        $activeId = (string) ($question['question_id'] ?? $question['id'] ?? '');
        if (! $question || $questionId !== $activeId) {
            return response()->json(['success' => false, 'message' => 'Pregunta no disponible.'], 410);
        }
        if (empty($question['closed_at_ms'])) {
            return response()->json(['success' => false, 'message' => 'La pregunta sigue abierta.'], 425);
        }

        $answer = $pgsql->table('trivia_answers')
            ->where('game_id', $gameId)->where('player_id', $userId)->where('question_id', $questionId)
            ->whereNull('deleted_at')->first(['is_correct', 'points_earned']);
        $score = (int) $pgsql->table('trivia_scores')->where('game_id', $gameId)->where('player_id', $userId)->value('final_score');

        return response()->json([
            'success' => true,
            'question_id' => $questionId,
            'answered' => $answer !== null,
            'is_correct' => (bool) ($answer->is_correct ?? false),
            'points_earned' => (int) ($answer->points_earned ?? 0),
            'correct_option_index' => (int) ($question['correct_answer'] ?? $question['correct_option_index'] ?? 0),
            'current_score' => $score,
        ]);
    }

    public function store(Request $request, string $gameId) : JsonResponse
    {
        $request->validate([
            'question_id' => ['required', 'string'],
            'selected_option_index' => ['required', 'integer', 'min:-1', 'max:3'],
            'response_time_ms' => ['required', 'integer', 'min:0'],
            'client_id' => ['nullable', 'string', 'max:64'],
            'network_type' => ['nullable', 'string', 'max:10'],
            // Señal débil anti-trampa (ver TriviaIntegrityService::TAB_AWAY). Un valor fuera de rango se ignora, no rechaza la respuesta.
            'blur_count' => ['nullable', 'integer', 'min:0', 'max:50'],
            'hidden_ms' => ['nullable', 'integer', 'min:0', 'max:600000'],
        ]);

        $pgsql = DB::connection('pgsql_trivia');
        $userId = (string) Auth::id();

        // ── 1. Obtener estado del juego desde Redis ───────────────────────────
        $gameState = $this->stateRepository->getState($gameId);
        if (! $gameState || ! $gameState->isActive()) {
            return response()->json(['success' => false, 'message' => 'Juego no activo.'], 422);
        }

        // ── 2. Validar la inscripción activa desde PostgreSQL ─────────────────
        // Redis puede conservar playerIds después de una salida, abandono o
        // soft-delete. La lista en memoria no es una autorización: la BD es la
        // fuente de verdad para permitir que un jugador responda.
        $isActiveParticipant = $pgsql->table('trivia_participants')
            ->where('room_id', $gameState->roomId)
            ->where('user_id', $userId)
            ->whereNull('deleted_at')
            // Registered/confirmed participants are valid here because the
            // current start flow does not transition them to "playing".
            // Exclude terminal states so eliminated/winner records cannot answer.
            ->whereIn('status', ['registered', 'confirmed', 'playing'])
            ->exists();

        if (! $isActiveParticipant) {
            return response()->json(['success' => false, 'message' => 'No estás inscrito activamente en esta partida.'], 404);
        }

        // ── 3. Obtener pregunta activa desde Redis ────────────────────────────
        $questionData = $this->stateRepository->getCurrentQuestion($gameId);
        if (! $questionData) {
            return response()->json(['success' => false, 'message' => 'No hay pregunta activa en este momento.'], 422);
        }

        $questionId = $request->input('question_id');

        // Verificar que el question_id enviado coincide con la pregunta activa
        $activeQuestionId = (string) ($questionData['question_id'] ?? $questionData['id'] ?? '');
        if ($questionId !== $activeQuestionId) {
            return response()->json(['success' => false, 'message' => 'Pregunta no activa.'], 422);
        }

        // Pregunta cerrada (fase de revelación): la respuesta correcta ya se
        // anunció a la sala, aceptar respuestas ahora sería regalarla.
        if (! empty($questionData['closed_at_ms'])) {
            return response()->json([
                'success' => false,
                'message' => 'La pregunta ya cerró.',
                'question_id' => $questionId,
            ], 409);
        }

        // ── 4. Evitar doble respuesta ─────────────────────────────────────────
        $alreadyAnswered = $pgsql->table('trivia_answers')
            ->where('game_id', $gameId)
            ->where('player_id', $userId)
            ->where('question_id', $questionId)
            ->exists();

        if ($alreadyAnswered) {
            return response()->json(['success' => false, 'message' => 'Ya respondiste esta pregunta.'], 409);
        }

        $selectedOptionIndex = (int) $request->input('selected_option_index');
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

        // Tiempo real server-side: ya NO se confía en response_time_ms enviado
        // por el cliente (podía mentir libremente). Fuente de verdad:
        // server_timestamp_ms persistido por GameEngineService::sendNextQuestion.
        // Se limita a $effectiveTimeLimitMs (no $timeLimitMs) para no rechazar
        // por "tiempo excedido" a un jugador con tiempo extra activo.
        $serverTimestampMs = (float) ($questionData['server_timestamp_ms'] ?? 0);

        // Sin marca de tiempo generada por el servidor no podemos validar el plazo
        // de forma segura. No convertir un estado incompleto en una respuesta válida.
        if ($serverTimestampMs <= 0) {
            Log::warning('[TriviaAnswerController] Falta server_timestamp_ms en la pregunta activa.', [
                'game_id' => $gameId,
                'question_id' => $questionId,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'No se puede validar el tiempo de esta pregunta. Intenta reconectar.',
            ], 422);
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

            return response()->json([
                'success' => false,
                'message' => 'No se puede validar el tiempo de esta pregunta. Intenta reconectar.',
            ], 422);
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

            return response()->json(['success' => false, 'message' => 'Velocidad de respuesta sospechosa.'], 422);
        }

        // Una respuesta recibida después del plazo se registra como tardía aunque
        // el cliente haya enviado una opción válida. Nunca concede puntos.
        $isLate = $selectedOptionIndex === -1 || $isPastDeadline;
        $isCorrect = ! $isLate && $selectedOptionIndex === $correctOptionIndex;

        // ── 5. Calcular puntos ────────────────────────────────────────────────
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

        // ── 6. Persistir respuesta ────────────────────────────────────────────
        // Respuesta y score deben confirmarse juntos. La restricción única de
        // (game_id, player_id, question_id) es la última defensa ante dos requests
        // simultáneas que pasen el chequeo previo de duplicados.
        try {
            $pgsql->transaction(function() use (
                $pgsql,
                $gameId,
                $userId,
                $gameState,
                $questionId,
                $isLate,
                $selectedOptionIndex,
                $isCorrect,
                $points,
                $responseTimeMs,
                $request,
                $timing,
            ) : void {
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
                    'selected_option_index' => $isLate ? -1 : $selectedOptionIndex,
                    'is_correct' => $isCorrect,
                    'points_earned' => $points,
                    'response_time_ms' => $responseTimeMs,
                    'is_late' => $isLate,
                    'client_id' => $request->input('client_id'),
                    'ip_hash' => TriviaIntegrityService::networkHash($request->ip()),
                    'device' => TriviaClientContext::device($request->userAgent()),
                    'network_type' => TriviaClientContext::networkType($request->input('network_type')),
                    'client_response_ms' => (int) $request->input('response_time_ms'),
                    'blur_count' => $request->filled('blur_count') ? (int) $request->input('blur_count') : null,
                    'hidden_ms' => $request->filled('hidden_ms') ? (int) $request->input('hidden_ms') : null,
                    'net_delay_ms' => TriviaClientContext::netDelayMs((int) $timing['elapsed_ms'], (int) $request->input('response_time_ms')),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $this->upsertScore($pgsql, $gameId, $userId, $isCorrect, $points, $responseTimeMs);
            });
        } catch (QueryException $e) {
            // PostgreSQL unique_violation: outra requisição já gravou a resposta.
            // A transação também reverte qualquer alteração parcial na pontuação.
            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
            if ($sqlState === '23505') {
                return response()->json([
                    'success' => false,
                    'message' => 'Ya respondiste esta pregunta.',
                ], 409);
            }

            throw $e;
        }

        $answeredCount = TriviaAnswerCounter::record($gameId, $questionId);

        // El consumo lógico del power-up ocurre solo después de que la respuesta
        // y el score quedaron persistidos. Un 409 o fallo de DB retorna antes.
        if ($doublePointsActive) {
            $this->powerUps->clearDoublePointsFlag($gameId, $userId, $questionId);
        }

        // Trivia Battle: la respuesta ya está guardada; ahora se acredita la
        // energía (idempotente por pregunta, un fallo no afecta a la respuesta).
        if ($isBattle) {
            $this->battle->rewardAnswer($gameId, $userId, $questionId, $isCorrect);
        }

        // El resultado (acierto, puntos, respuesta correcta) NO se devuelve aquí:
        // revelarlo antes de cerrar la pregunta permitiría pasarle la respuesta
        // a quien aún no responde. Cada jugador recibe su resultado por su
        // pedirlo al cerrarse la pregunta (GET .../my-result).

        // ── 9. Cierre anticipado: todos respondieron → revelación ─────────────
        // closeQuestion() anuncia la respuesta correcta a la sala y programa la
        // siguiente pregunta tras la fase de revelación (ya no se salta directo).
        try {
            $this->gameEngine->closeQuestionIfEveryoneAnswered($gameId, $questionId);
        } catch (Throwable $e) {
            Log::error('[TriviaAnswerController] Error cerrando la pregunta', [
                'game_id' => $gameId,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'success' => true,
            'question_id' => $questionId,
            'accepted' => true,
            'is_late' => $isLate,
            // Cuántos llevan respondida la pregunta (solo el número, sin opciones): se muestra «respondieron N de M» sin un
            // broadcast por respuesta. Son datos aproximados del contador de caché; nulos si no hay.
            'answered_count' => $answeredCount,
            'players' => TriviaAnswerCounter::expectedPlayers($gameId),
        ]);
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
