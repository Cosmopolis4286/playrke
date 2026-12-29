<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Contracts\GameEngineInterface;
use App\Domains\Games\Trivia\Contracts\GameStateRepositoryInterface;
use App\Domains\Games\Trivia\DTOs\GameStateDTO;
use App\Domains\Games\Trivia\DTOs\QuestionDTO;
use App\Domains\Games\Trivia\Events\GameStarted;
use App\Domains\Games\Trivia\Events\QuestionSent;
use App\Domains\Games\Trivia\Exceptions\Game\TriviaGameException;
use App\Domains\Games\Trivia\Models\TriviaGame;
use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Events\Games\Trivia\TriviaGameCancelled;
use App\Events\Games\Trivia\TriviaGameStarted;
use App\Events\Games\Trivia\TriviaQuestionClosed;
use App\Jobs\Games\Trivia\AdvanceTriviaQuestion;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Servicio: Motor de Juego de Trivia.
 *
 * Contiene toda la lógica de negocio del juego:
 * - Iniciar juego
 * - Enviar preguntas
 * - Validar respuestas
 * - Calcular puntajes
 * - Manejar estado del juego
 *
 * Este servicio es independiente de la infraestructura
 * y puede ser portado a otros frameworks o microservicios.
 */
class GameEngineService implements GameEngineInterface
{
    /**
     * Segundos de la revelación: los de la config, más unos extra si la pregunta trae explicación (para poder leerla).
     */
    public static function revealSecondsFor(?string $explanation) : int
    {
        $base = max(0, (int) config('trivia.game.reveal_seconds', 4));

        return filled($explanation) ? $base + max(0, (int) config('trivia.game.explanation_extra_seconds', 4)) : $base;
    }

    public function __construct(
        private readonly GameStateRepositoryInterface $stateRepository,
        private readonly ScoreService $scoreService,
        private readonly TriviaPauseService $pauseService,
        private readonly TriviaGameFinisher $finisher,
    ) {
    }

    /**
     * Cancelar juego.
     */
    public function cancelGame(string $gameId, string $reason) : void
    {
        $state = $this->stateRepository->getState($gameId);

        if (! $state) {
            return;
        }

        $cancelledState = $state->withStatus('cancelled');
        $this->stateRepository->saveState($gameId, $cancelledState);

        // Actualizar DB
        TriviaGame::where('id', $gameId)->update([
            'status' => 'cancelled',
            'ended_at' => now(),
            'metadata' => ['cancellation_reason' => $reason],
        ]);

        // Notificar a jugadores
        try {
            broadcast(new TriviaGameCancelled($state->roomId, $gameId, $reason));
        } catch (Throwable $e) {
            Log::warning('[GameEngine] broadcast TriviaGameCancelled falló: ' . $e->getMessage());
        }
    }

    /**
     * {@inheritDoc}
     *
     * Ciclo de una pregunta: abierta → cerrada (fase de revelación) → siguiente.
     * Comparte el lock de avance con sendNextQuestion() para que un cierre y un
     * avance nunca se crucen sobre la misma pregunta.
     */
    public function closeQuestion(string $gameId, string $questionId, string $reason) : bool
    {
        $lock = Cache::lock("trivia:game:{$gameId}:advance-question", 30);

        // A diferencia del avance, un cierre no debe perderse por contención:
        // espera brevemente a que termine la operación en curso.
        if (! $lock->block(5)) {
            return false;
        }

        $revealSeconds = 0;

        try {
            $state = $this->stateRepository->getState($gameId);

            if (! $state || ! $state->isActive()) {
                return false;
            }

            $current = $this->stateRepository->getCurrentQuestion($gameId);

            if (! TriviaQuestionAdvanceGuard::matchesExpectedQuestion($questionId, $current)
                || ! empty($current['closed_at_ms'])) {
                return false;
            }

            $current['closed_at_ms'] = microtime(true) * 1000;
            $current['close_reason'] = $reason;
            $this->stateRepository->saveCurrentQuestion($gameId, $current);

            $this->stateRepository->updateField(
                $gameId,
                'metadata',
                array_merge($state->metadata, ['last_activity' => time()]),
            );

            $options = $current['options'] ?? [];
            if (is_string($options)) {
                $options = json_decode($options, true) ?? [];
            }

            $explanation = filled($current['explanation'] ?? null) ? (string) $current['explanation'] : null;
            $revealSeconds = self::revealSecondsFor($explanation);

            $stats = TriviaQuestionStats::forQuestion($gameId, $questionId, count($options));
            $correctOptionIndex = (int) ($current['correct_answer'] ?? $current['correct_option_index'] ?? 0);
            $this->recordQuestionClosed($gameId, $questionId, count($state->playerIds), $stats['answered'], (int) ($stats['distribution'][$correctOptionIndex] ?? 0));

            try {
                broadcast(new TriviaQuestionClosed(
                    roomId: $state->roomId,
                    gameId: $gameId,
                    questionId: $questionId,
                    questionIndex: $state->currentQuestionIndex,
                    totalQuestions: $state->totalQuestions,
                    correctOptionIndex: $correctOptionIndex,
                    distribution: $stats['distribution'],
                    answeredCount: $stats['answered'],
                    playerCount: count($state->playerIds),
                    revealSeconds: $revealSeconds,
                    reason: $reason,
                    explanation: $explanation,
                ));
            } catch (Throwable $e) {
                Log::warning('[GameEngine] broadcast TriviaQuestionClosed falló: ' . $e->getMessage());
            }
        } finally {
            $lock->release();
        }

        // El resultado individual (acierto, puntos, puntaje) ya no se emite jugador por jugador: cada cliente lo pide
        // por HTTP al recibir el cierre (TriviaAnswerController::result), con la respuesta correcta ya pública.

        // Fuera del lock: con la cola 'sync' el job corre en el acto y
        // necesita tomar el mismo lock para avanzar.
        AdvanceTriviaQuestion::dispatch($gameId, $questionId, AdvanceTriviaQuestion::PHASE_ADVANCE)
            ->delay(now()->addSeconds($revealSeconds));

        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function closeQuestionIfEveryoneAnswered(string $gameId, string $questionId) : bool
    {
        // Camino barato (la gran mayoría de las respuestas): si el contador en caché dice que aún faltan, ni se decodifica
        // el estado ni se consulta la base. Solo cuando parece completo se confirma con la consulta exacta de abajo.
        if (TriviaAnswerCounter::surelyMissing($gameId, $questionId)) {
            return false;
        }

        $state = $this->stateRepository->getState($gameId);

        if (! $state || ! $state->isActive() || empty($state->playerIds)) {
            return false;
        }

        $pgsql = DB::connection('pgsql_trivia');

        // Redis conserva la lista inicial de jugadores aunque alguien abandone:
        // solo los participantes activos deben bloquear el cierre anticipado.
        $activePlayerIds = $pgsql->table('trivia_participants')
            ->where('room_id', $state->roomId)
            ->whereIn('user_id', $state->playerIds)
            ->whereNull('deleted_at')
            ->whereIn('status', ['registered', 'confirmed', 'playing'])
            ->distinct()
            ->pluck('user_id')
            ->map(fn ($id) => (string) $id)
            ->all();

        if (empty($activePlayerIds)) {
            return false;
        }

        TriviaAnswerCounter::rememberExpectedPlayers($gameId, count($activePlayerIds));

        $answeredCount = $pgsql->table('trivia_answers')
            ->where('game_id', $gameId)
            ->where('question_id', $questionId)
            ->whereNull('deleted_at')
            ->whereIn('player_id', $activePlayerIds)
            ->distinct()
            ->count('player_id');

        if ($answeredCount < count($activePlayerIds)) {
            return false;
        }

        return $this->closeQuestion($gameId, $questionId, 'all_answered');
    }

    /**
     * Finalizar juego.
     * Sincroniza trivia_participants, actualiza skill ratings, distribuye premios
     * y emite el evento broadcast a todos los jugadores.
     */
    public function finishGame(string $gameId) : GameStateDTO
    {
        // Lo llaman el avance de preguntas (job y HTTP), FinishGameAction y
        // trivia:auto-finish-stale-games. Sin serializar, dos llamadas casi
        // simultáneas veían el estado "no terminado" y ambas cerraban la
        // partida: ranking, scores y reparto de premios dos veces. La segunda
        // espera el lock y encuentra la partida ya terminada.
        $lock = Cache::lock("trivia:game:{$gameId}:finish", 120);
        $lock->block(30);

        try {
            return $this->finisher->finishLocked($gameId);
        } finally {
            $lock->release();
        }
    }

    /**
     * Termina una partida cuyo estado en Redis se perdió (reinicio, expiración o desalojo): reconstruye un
     * estado mínimo desde la BD y la cierra con los puntajes ya guardados. Lo usa TriviaGameWatchdog.
     */
    public function finishGameFromDatabase(string $gameId) : GameStateDTO
    {
        if (! $this->stateRepository->getState($gameId)) {
            $game = TriviaGame::findOrFail($gameId);
            $playerIds = DB::connection('pgsql_trivia')
                ->table('trivia_participants')
                ->where('room_id', (string) $game->room_id)
                ->whereNull('deleted_at')
                ->whereNotIn('status', ['abandoned'])
                ->pluck('user_id')
                ->map(fn ($id) => (string) $id)
                ->all();

            $this->stateRepository->saveState($gameId, new GameStateDTO(
                gameId: $gameId,
                roomId: (string) $game->room_id,
                status: 'active',
                currentQuestionIndex: (int) $game->total_questions,
                totalQuestions: (int) $game->total_questions,
                startTime: $game->started_at?->timestamp,
                endTime: null,
                playerIds: $playerIds,
                scores: [],
                metadata: ['recovered_from_database' => true, 'last_activity' => time()],
            ));
        }

        return $this->finishGame($gameId);
    }

    /**
     * Obtener pregunta actual.
     */
    public function getCurrentQuestion(string $gameId) : ?QuestionDTO
    {
        $questionData = $this->stateRepository->getCurrentQuestion($gameId);

        if (! $questionData) {
            return null;
        }

        return QuestionDTO::fromArray($questionData);
    }

    /**
     * Obtener estado actual.
     */
    public function getGameState(string $gameId) : GameStateDTO
    {
        $state = $this->stateRepository->getState($gameId);

        if (! $state) {
            throw TriviaGameException::gameNotFound();
        }

        return $state;
    }

    /**
     * Verificar si juego está activo.
     */
    public function isGameActive(string $gameId) : bool
    {
        $state = $this->stateRepository->getState($gameId);

        return $state && $state->isActive();
    }

    /**
     * Enviar siguiente pregunta.
     */
    public function sendNextQuestion(string $gameId, ?string $expectedQuestionId = null) : ?QuestionDTO
    {
        // Serialize advances across HTTP requests and timeout jobs. The expected
        // question ID makes the operation idempotent: a caller that waited for
        // another advance cannot accidentally skip the newly sent question.
        $lock = Cache::lock("trivia:game:{$gameId}:advance-question", 30);

        if (! $lock->get()) {
            return null;
        }

        try {
            if ($expectedQuestionId !== null) {
                $current = $this->stateRepository->getCurrentQuestion($gameId);

                if (! TriviaQuestionAdvanceGuard::matchesExpectedQuestion($expectedQuestionId, $current)) {
                    return null;
                }
            }

            return $this->sendNextQuestionLocked($gameId);
        } finally {
            $lock->release();
        }
    }

    /**
     * Iniciar un nuevo juego en una sala.
     */
    public function startGame(string $roomId, array $playerIds) : GameStateDTO
    {
        [$room, $game, $playerIds, $insufficient] = $this->createGameLocked($roomId, $playerIds);

        if ($insufficient !== null) {
            throw TriviaGameException::insufficientQuestions(...$insufficient);
        }

        // Crear estado inicial en Redis
        $gameState = new GameStateDTO(
            gameId: (string) $game->id,
            roomId: $roomId,
            status: 'active',
            currentQuestionIndex: 0,
            totalQuestions: $game->total_questions,
            startTime: time(),
            endTime: null,
            playerIds: $playerIds,
            scores: [],
            metadata: [
                'game_code' => $game->game_code,
                'room_title' => $room->title,
                'last_activity' => time(),
            ],
        );

        $this->stateRepository->saveState($gameState->gameId, $gameState);

        // Inicializar puntuaciones
        foreach ($playerIds as $playerId) {
            $this->scoreService->updateScore($gameState->gameId, $playerId, 0);
        }

        // Emitir evento de dominio
        event(new GameStarted($gameState));

        // Broadcast WebSocket para que WaitingRoom redirija a /play/{gameId}
        try {
            broadcast(new TriviaGameStarted(
                roomId: $roomId,
                roomCode: $room->code,
                gameId: (string) $game->id,
                totalQuestions: $game->total_questions,
                timePerQuestion: $room->time_per_question,
            ));
        } catch (Throwable $e) {
            Log::warning('[GameEngine] broadcast TriviaGameStarted falló: ' . $e->getMessage());
        }

        return $gameState;
    }

    /** DTO de la pregunta desde el banco global (question_text, options jsonb, correct_option_index, time_limit_seconds). */
    private function buildQuestionDto(TriviaQuestion $question, string $gameId, ?TriviaRoom $room, int $questionNumber) : QuestionDTO
    {
        return new QuestionDTO(
            questionId: (string) $question->id,
            gameId: $gameId,
            questionNumber: $questionNumber,
            questionText: $question->question_text,
            imageUrl: $question->image_url ?? null,
            options: is_array($question->options) ? $question->options : json_decode($question->options, true) ?? [],
            // El tiempo lo fija la sala (decisión del anfitrión). El límite propio
            // de la pregunta solo aplica si la sala no define uno: la columna
            // time_limit_seconds es NOT NULL con default 15, así que antes el
            // "tiempo por pregunta" configurado en la sala se ignoraba siempre.
            timeLimitSeconds: (int) ($room?->time_per_question ?: $question->time_limit_seconds ?: 20),
            correctAnswer: (string) ($question->correct_option_index ?? 0),
            points: (int) ($question->points ?? 100),
            serverTimestampMs: microtime(true) * 1000,
            explanation: filled($question->explanation) ? (string) $question->explanation : null,
        );
    }

    /**
     * Fase transaccional del arranque: bloquea la sala, toma el snapshot de inscritos, verifica que haya preguntas
     * suficientes y crea la partida. Devuelve [sala, partida|null, jugadores, [disponibles, requeridas]|null].
     *
     * @return array{0: TriviaRoom, 1: ?TriviaGame, 2: array<int, string>, 3: ?array{0: int, 1: int}}
     */
    private function createGameLocked(string $roomId, array $playerIds) : array
    {
        // lockForUpdate() serializa dos StartGameAction concurrentes sobre la
        // misma sala (doble clic del host, o el cron de scheduled_at
        // corriendo justo cuando el host también inicia manualmente): sin el
        // lock, ambas leían canStart()=true antes de que cualquiera creara
        // el TriviaGame, resultando en dos partidas 'playing' para la misma
        // sala y, más grave, en PrizeDistributionService::distribute()
        // ejecutándose dos veces al finalizar cada una.
        return DB::connection('pgsql_trivia')->transaction(function() use ($roomId, $playerIds) {
            $room = TriviaRoom::lockForUpdate()->findOrFail($roomId);

            if (! $room->canStart()) {
                throw TriviaGameException::roomCannotStart();
            }

            // Snapshot authoritative participants only after acquiring the room lock.
            // JoinRoomAction takes the same lock, so registrations either commit before
            // this query and are included, or observe status=playing and are rejected.
            $registeredPlayerIds = DB::connection('pgsql_trivia')
                ->table('trivia_participants')
                ->where('room_id', $roomId)
                ->whereNull('deleted_at')
                ->whereIn('status', ['confirmed', 'registered'])
                ->orderBy('registered_at')
                ->pluck('user_id')
                ->map(fn ($id) => (string) $id)
                ->unique()
                ->values()
                ->all();

            // Production room starts have persisted participants and always use
            // that locked snapshot. Keep the explicit playerIds fallback for
            // legacy/direct GameEngineInterface callers that start synthetic games
            // without creating trivia_participants (including isolated unit tests).
            $playerIds = $registeredPlayerIds !== []
                ? $registeredPlayerIds
                : array_values(array_unique(array_map('strval', $playerIds)));

            if ($playerIds === []) {
                throw TriviaGameException::roomCannotStart();
            }

            // total_questions desde la configuración de la sala (banco global, sin room_id)
            $totalQuestions = max(1, (int) $room->question_count);

            // Sin preguntas suficientes la partida terminaba vacía (o corta) y se
            // quedaba con la entrada. Se deja la sala en 'cancelling' (se confirma
            // aunque se lance la excepción: ver abajo) para que StartGameAction —o,
            // si eso falla, trivia:cancel-stale-rooms— reembolse y la cierre.
            $availableQuestions = TriviaQuestion::availableCount();
            if ($availableQuestions < $totalQuestions) {
                $room->update(['status' => 'cancelling']);

                return [$room, null, $playerIds, [$availableQuestions, $totalQuestions]];
            }

            // Crear juego en base de datos
            $game = TriviaGame::create([
                'room_id' => $roomId,
                'game_code' => strtoupper(Str::random(6)),
                'status' => 'playing',
                'total_questions' => $totalQuestions,
                'time_per_question' => $room->time_per_question,
                'player_count' => count($playerIds),
                'started_at' => now(),
            ]);

            // Actualizar sala dentro de la misma transacción/lock — evita que
            // otra request vea 'waiting' entre el commit del juego y este update.
            $room->update(['status' => 'playing', 'started_at' => now()]);

            return [$room, $game, $playerIds, null];
        });
    }

    /** Entrega las Pistas de Battle al abrir la pregunta; un fallo nunca detiene la partida. */
    private function deliverBattleHints(string $roomId, string $gameId, QuestionDTO $question, int $index) : void
    {
        if (! config('trivia.battle.enabled')) {
            return;
        }

        try {
            $battle = app(TriviaBattleService::class);
            if ($battle->isBattleRoom($roomId)) {
                $battle->deliverHints($gameId, $question->questionId, $index, (int) $question->correctAnswer, count($question->options));
            }
        } catch (Throwable $e) {
            Log::error('[GameEngine] Error entregando Pistas de Battle: ' . $e->getMessage(), ['game_id' => $gameId]);
        }
    }

    /**
     * Elige la siguiente pregunta del banco global sin repetir las ya enviadas; prefiere la categoría de la sala y
     * cae al banco completo si esa categoría se agotó.
     *
     * @param array<int, string> $usedIds
     */
    private function pickNextQuestion(?TriviaRoom $room, array $usedIds) : ?TriviaQuestion
    {
        $query = TriviaQuestion::where('is_active', true)
            ->whereNotIn('id', $usedIds);

        if ($room?->category) {
            // Intenta con la categoría de la sala primero
            $questionWithCat = (clone $query)->where('category', $room->category)->inRandomOrder()->first();
            $question = $questionWithCat ?? $query->inRandomOrder()->first();
        } else {
            $question = $query->inRandomOrder()->first();
        }

        return $question;
    }

    /** Métrica: cierre de la pregunta con cuántos respondieron y cuántos acertaron. */
    private function recordQuestionClosed(string $gameId, string $questionId, int $players, int $answered, int $correct) : void
    {
        try {
            $table = DB::connection('pgsql_trivia')->table('trivia_game_questions')->where('game_id', $gameId)->where('question_id', $questionId);
            $row = (clone $table)->first(['sent_at']);
            $table->update([
                'is_closed' => true,
                'answered_at' => now(),
                'question_duration_ms' => $row?->sent_at ? (int) abs(\Illuminate\Support\Carbon::parse($row->sent_at)->diffInMilliseconds(now())) : null,
                'players_count' => $players,
                'answered_count' => $answered,
                'correct_count' => $correct,
                'updated_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('[GameEngine] No se pudo registrar el cierre de la pregunta: ' . $e->getMessage());
        }
    }

    /**
     * Perform the state mutation while the per-game advance lock is held.
     */
    /**
     * Métrica: deja constancia de la pregunta enviada (trivia_game_questions) y suma su uso.
     * Nunca debe romper la partida: un fallo solo se registra en el log.
     */
    private function recordQuestionSent(string $gameId, TriviaQuestion $question, int $orderIndex, int $players, int $timeLimit) : void
    {
        try {
            $pgsql = DB::connection('pgsql_trivia');
            $pgsql->table('trivia_game_questions')->insertOrIgnore([
                'id' => TriviaGame::generateSnowflakeId(),
                'game_id' => $gameId,
                'question_id' => (string) $question->id,
                'order_index' => $orderIndex,
                'time_limit_seconds' => $timeLimit,
                'points' => (int) ($question->points ?? 100),
                'is_closed' => false,
                'sent_at' => now(),
                'players_count' => $players,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $pgsql->table('trivia_questions')->where('id', (string) $question->id)->increment('times_used');
        } catch (Throwable $e) {
            Log::warning('[GameEngine] No se pudo registrar la pregunta enviada: ' . $e->getMessage());
        }
    }

    /**
     * Resuelve las habilidades de la pregunta que acaba de terminar (solo salas
     * Battle). Un fallo se registra y nunca detiene la partida.
     */
    private function resolveBattleRound(GameStateDTO $state) : void
    {
        if (! config('trivia.battle.enabled')) {
            return;
        }

        try {
            $current = $this->stateRepository->getCurrentQuestion($state->gameId);
            if (! $current) {
                return;
            }

            $battle = app(TriviaBattleService::class);
            if (! $battle->isBattleRoom($state->roomId)) {
                return;
            }

            $battle->resolveRound(
                $state->gameId,
                (string) ($current['question_id'] ?? $current['id'] ?? ''),
                $state->currentQuestionIndex,
                (int) ($current['time_limit_seconds'] ?? 20) * 1000,
                $state->roomId,
            );
        } catch (Throwable $e) {
            Log::error('[GameEngine] Error resolviendo la ronda de Battle: ' . $e->getMessage(), ['game_id' => $state->gameId]);
        }
    }

    private function sendNextQuestionLocked(string $gameId) : ?QuestionDTO
    {
        $state = $this->stateRepository->getState($gameId);

        if (! $state || ! $state->isActive()) {
            return null;
        }

        // Verificar si hay más preguntas
        if ($state->currentQuestionIndex >= $state->totalQuestions) {
            $this->finishGame($gameId);

            return null;
        }

        // Trivia Battle: antes de abrir la siguiente pregunta se resuelven las
        // habilidades de la que termina. No hace nada en salas clásicas.
        $this->resolveBattleRound($state);

        // Avanzar índice
        $newState = $state->advanceQuestion();
        $this->stateRepository->saveState($gameId, $newState);

        // Obtener pregunta del banco global, evitando repetir preguntas ya enviadas.
        // Filtra por categoría de la sala si está configurada.
        $room = TriviaRoom::find($state->roomId);

        // IDs ya usados en este juego (guardados en metadata del estado)
        $usedIds = $state->metadata['used_question_ids'] ?? [];

        $question = $this->pickNextQuestion($room, $usedIds);

        if (! $question) {
            // No quedan preguntas disponibles → terminar juego
            $this->finishGame($gameId);

            return null;
        }

        $this->recordQuestionSent($gameId, $question, (int) $newState->currentQuestionIndex, count($state->playerIds), (int) ($room?->time_per_question ?: $question->time_limit_seconds ?: 20));

        // Guardar el ID usado para no repetirlo
        $usedIds[] = (string) $question->id;
        $updatedMetadata = array_merge($state->metadata, [
            'used_question_ids' => $usedIds,
            'last_activity' => time(),
        ]);
        $newState = new \App\Domains\Games\Trivia\DTOs\GameStateDTO(
            gameId: $newState->gameId,
            roomId: $newState->roomId,
            status: $newState->status,
            currentQuestionIndex: $newState->currentQuestionIndex,
            totalQuestions: $newState->totalQuestions,
            startTime: $newState->startTime,
            endTime: $newState->endTime,
            playerIds: $newState->playerIds,
            scores: $newState->scores,
            metadata: $updatedMetadata,
        );
        $this->stateRepository->saveState($gameId, $newState);

        // Crear DTO desde el banco global (campos: question_text, options jsonb, correct_option_index, time_limit_seconds)
        $questionDto = $this->buildQuestionDto($question, $gameId, $room, (int) $newState->currentQuestionIndex);

        // Guardar en Redis
        $this->stateRepository->saveCurrentQuestion($gameId, $questionDto->toArray());

        // Broadcast WebSocket a todos en la sala
        try {
            broadcast(new \App\Events\Games\Trivia\TriviaQuestionSent(
                roomId: $state->roomId,
                gameId: $gameId,
                questionIndex: $newState->currentQuestionIndex,
                totalQuestions: $newState->totalQuestions,
                question: $questionDto->forClient(),
            ));
        } catch (Throwable $e) {
            Log::warning('[GameEngine] broadcast TriviaQuestionSent falló: ' . $e->getMessage());
        }

        $this->deliverBattleHints($state->roomId, $gameId, $questionDto, $newState->currentQuestionIndex);

        // Evento de dominio (para listeners internos)
        event(new QuestionSent(question: $questionDto, gameId: $gameId, serverTimestamp: time()));

        // Cierre por tiempo: si no todos responden antes del vencimiento, el job
        // cierra la pregunta (revelación) y programa la siguiente. El job
        // respeta los bonus individuales de extra_time antes de cerrar.
        $delaySeconds = $questionDto->timeLimitSeconds + max(0, (int) config('trivia.game.close_grace_seconds', 1));
        AdvanceTriviaQuestion::dispatch($gameId, $questionDto->questionId, AdvanceTriviaQuestion::PHASE_CLOSE)
            ->delay(now()->addSeconds($delaySeconds));

        // Detección de desconexión masiva: se evalúa DESPUÉS de registrar el
        // avance (used_question_ids ya incluye la pregunta que se acaba de
        // enviar) — no tiene efecto en la primera pregunta de la partida,
        // que nunca acumula suficiente historial para juzgar inactividad.
        $this->pauseService->maybeAutoPause($gameId, $state->roomId);

        return $questionDto;
    }
}
