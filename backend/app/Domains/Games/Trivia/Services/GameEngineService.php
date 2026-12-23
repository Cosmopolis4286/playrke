<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Contracts\GameEngineInterface;
use App\Domains\Games\Trivia\Contracts\GameStateRepositoryInterface;
use App\Domains\Games\Trivia\DTOs\AnswerResultDTO;
use App\Domains\Games\Trivia\DTOs\GameStateDTO;
use App\Domains\Games\Trivia\DTOs\QuestionDTO;
use App\Domains\Games\Trivia\Events\GameFinished;
use App\Domains\Games\Trivia\Events\GameStarted;
use App\Domains\Games\Trivia\Events\QuestionSent;
use App\Domains\Games\Trivia\Events\ScoreUpdated;
use App\Domains\Games\Trivia\Exceptions\Game\TriviaGameException;
use App\Domains\Games\Trivia\Models\TriviaGame;
use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Events\Games\Trivia\TriviaGameCancelled;
use App\Events\Games\Trivia\TriviaGameFinished;
use App\Events\Games\Trivia\TriviaGameStarted;
use App\Events\Games\Trivia\TriviaQuestionClosed;
use App\Jobs\Games\Trivia\AdvanceTriviaQuestion;
use App\Jobs\Games\Trivia\BroadcastTriviaQuestionResults;
use App\Models\GameParticipation;
use App\Models\User;
use App\Services\Games\GameCompletionService;
use App\Services\User\UserLevelService;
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
    public function __construct(
        private readonly GameStateRepositoryInterface $stateRepository,
        private readonly ScoreService $scoreService,
        private readonly PrizeDistributionService $prizeService,
        private readonly TeamScoreService $teamScoreService,
        private readonly SkillRatingService $skillRatingService,
        private readonly GameCompletionService $gameCompletionService,
        private readonly UserLevelService $userLevelService,
        private readonly TriviaPauseService $pauseService,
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

        $revealSeconds = max(0, (int) config('trivia.game.reveal_seconds', 4));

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
                ));
            } catch (Throwable $e) {
                Log::warning('[GameEngine] broadcast TriviaQuestionClosed falló: ' . $e->getMessage());
            }
        } finally {
            $lock->release();
        }

        // Resultado individual (acierto, puntos, puntaje) a cada jugador por su
        // canal privado: recién ahora, con la respuesta correcta ya pública.
        BroadcastTriviaQuestionResults::dispatch($gameId, $questionId, $correctOptionIndex);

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
            return $this->finishGameLocked($gameId);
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
        // lockForUpdate() serializa dos StartGameAction concurrentes sobre la
        // misma sala (doble clic del host, o el cron de scheduled_at
        // corriendo justo cuando el host también inicia manualmente): sin el
        // lock, ambas leían canStart()=true antes de que cualquiera creara
        // el TriviaGame, resultando en dos partidas 'playing' para la misma
        // sala y, más grave, en PrizeDistributionService::distribute()
        // ejecutándose dos veces al finalizar cada una.
        [$room, $game, $playerIds, $insufficient] = DB::connection('pgsql_trivia')->transaction(function() use ($roomId, $playerIds) {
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

    /**
     * Validar respuesta de jugador.
     */
    public function submitAnswer(
        string $gameId,
        string $playerId,
        string $answer,
        float $responseTimeMs,
    ) : AnswerResultDTO {
        $state = $this->stateRepository->getState($gameId);

        if (! $state || ! $state->isActive()) {
            throw TriviaGameException::gameNotActive();
        }

        // Obtener pregunta actual
        $questionDto = $this->getCurrentQuestion($gameId);

        if (! $questionDto) {
            throw TriviaGameException::noActiveQuestion();
        }

        // Rechazar respuesta duplicada ANTES de tocar cualquier estado
        // (Redis o Postgres). Antes de este chequeo, updateScore() (línea
        // más abajo) se ejecutaba primero y el INSERT en trivia_answers
        // (protegido por unique(game_id,player_id,question_id)) después —
        // un reintento de red o doble tap incrementaba el score en Redis y
        // luego fallaba en el INSERT con una excepción de BD sin capturar
        // específicamente, dejando el score con el incremento fantasma sin
        // rollback. Verificar aquí, antes de mutar nada, es más seguro que
        // revertir después de un fallo a mitad de camino.
        $alreadyAnswered = DB::connection('pgsql_trivia')
            ->table('trivia_answers')
            ->where('game_id', $gameId)
            ->where('player_id', $playerId)
            ->where('question_id', $questionDto->questionId)
            ->whereNull('deleted_at')
            ->exists();

        if ($alreadyAnswered) {
            throw TriviaGameException::alreadyAnswered();
        }

        // Validar respuesta
        $isCorrect = $questionDto->isCorrect($answer);
        $basePoints = $questionDto->points ?? 100;

        // Obtener puntuación actual
        $currentScoreDto = $this->scoreService->getPlayerScore($gameId, $playerId);
        $currentScore = $currentScoreDto->totalScore;
        $currentPosition = $currentScoreDto->position;

        // Crear resultado
        $result = AnswerResultDTO::create(
            gameId: $gameId,
            playerId: $playerId,
            questionId: $questionDto->questionId,
            submittedAnswer: $answer,
            isCorrect: $isCorrect,
            basePoints: $basePoints,
            responseTimeMs: $responseTimeMs,
            currentScore: $currentScore,
            currentPosition: $currentPosition,
            correctAnswer: $questionDto->correctAnswer,
        );

        // Actualizar puntuación
        $newScore = $currentScoreDto->addPoints(
            $result->pointsEarned,
            $isCorrect,
            $responseTimeMs,
        );

        $this->scoreService->updateScore($gameId, $playerId, $newScore->totalScore, [
            'correct_answers' => $newScore->correctAnswers,
            'wrong_answers' => $newScore->wrongAnswers,
            'streak' => $newScore->streak,
            'max_streak' => $newScore->maxStreak,
            'average_response_time_ms' => $newScore->averageResponseTimeMs,
        ]);

        // Marcar actividad reciente para que shouldAutoFinish() no cierre el
        // juego por timeout mientras los jugadores siguen respondiendo.
        $this->stateRepository->updateField(
            $gameId,
            'metadata',
            array_merge($state->metadata, ['last_activity' => time()]),
        );

        // Persistir respuesta en DB
        // (Se puede hacer async vía Job para no bloquear)
        \App\Domains\Games\Trivia\Models\TriviaAnswer::create([
            'game_id' => $gameId,
            'player_id' => $playerId,
            'question_id' => $questionDto->questionId,
            'selected_option_index' => (int) $answer,
            'is_correct' => $isCorrect,
            'points_earned' => $result->pointsEarned,
            'response_time_ms' => $responseTimeMs,
        ]);

        // Emitir eventos
        event(new \App\Domains\Games\Trivia\Events\AnswerSubmitted($result));

        // Actualizar leaderboard
        $leaderboard = $this->scoreService->getLeaderboard($gameId);
        event(new ScoreUpdated($leaderboard, $playerId));

        return $result;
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
        $answers = DB::connection('pgsql_trivia')
            ->table('trivia_answers')
            ->where('game_id', $gameId)
            ->orderBy('created_at')
            ->get(['player_id', 'is_correct']);

        $maxStreaks = [];
        foreach ($answers->groupBy('player_id') as $playerId => $playerAnswers) {
            $streak = 0;
            $max = 0;
            foreach ($playerAnswers as $answer) {
                if ($answer->is_correct) {
                    $streak++;
                    $max = max($max, $streak);
                } else {
                    $streak = 0;
                }
            }
            $maxStreaks[$playerId] = $max;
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

    private function finishGameLocked(string $gameId) : GameStateDTO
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

            foreach ($finalRanks as $rank) {
                \App\Domains\Games\Trivia\Models\TriviaScore::updateOrCreate(
                    ['game_id' => $gameId, 'player_id' => $rank['playerId']],
                    [
                        'final_score' => $rank['totalScore'],
                        'correct_answers' => $rank['correctAnswers'],
                        'wrong_answers' => $rank['wrongAnswers'],
                        'average_response_time_ms' => (int) round($rank['avgTimeMs']),
                        'position' => $rank['position'],
                        'max_streak' => $rank['maxStreak'],
                        'total_questions' => $rank['totalQuestions'],
                        'total_response_time_ms' => $rank['totalResponseTimeMs'],
                        'is_winner' => $rank['position'] === 1,
                    ],
                );
            }

            // Sincroniza trivia_participants: posición final y puntuación (el premio la pasa a 'winner').
            foreach ($finalRanks as $rank) {
                DB::connection('pgsql_trivia')
                    ->table('trivia_participants')
                    ->where('room_id', $state->roomId)
                    ->where('user_id', $rank['playerId'])
                    ->update([
                        'final_rank' => $rank['position'],
                        'total_score' => $rank['totalScore'],
                        'correct_answers' => $rank['correctAnswers'],
                        'wrong_answers' => $rank['wrongAnswers'],
                        'total_time' => round($rank['totalResponseTimeMs'] / 1000, 3),
                        'status' => 'playing',
                        'updated_at' => now(),
                    ]);
            }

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

        // ── 7. Actualizar skill ratings ─────────────────────────────────────
        try {
            $this->skillRatingService->updateAfterGame($finalRanks);
        } catch (Throwable $e) {
            Log::warning('[GameEngine] Error actualizando skill ratings: ' . $e->getMessage());
        }

        // ── 7.5. XP y logros por partida jugada/ganada ──────────────────────
        // Falla contenida: no debe afectar los premios ya distribuidos en el paso 6.
        try {
            $this->reportGameCompletion($finalRanks, $state->roomId);
        } catch (Throwable $e) {
            Log::warning('[GameEngine] Error al otorgar XP/logros: ' . $e->getMessage());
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

        try {
            broadcast(new TriviaGameFinished(
                roomId: $state->roomId,
                gameId: $gameId,
                leaderboard: $broadcastLeaderboard,
            ));
        } catch (Throwable $e) {
            Log::warning('[GameEngine] broadcast TriviaGameFinished falló: ' . $e->getMessage());
        }

        return $finalState;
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

    /**
     * Otorga XP y evalúa logros para cada participante de la partida.
     * position === 1 se considera victoria (ver TriviaScore::is_winner, misma regla).
     *
     * @param array<int, array{playerId: string, position: int}> $finalRanks
     */
    private function reportGameCompletion(array $finalRanks, string $roomId) : void
    {
        $xpForPlaying = $this->userLevelService->calculateXpReward('game_played');
        $xpForWinning = $this->userLevelService->calculateXpReward('game_won');

        foreach ($finalRanks as $rank) {
            $user = User::find((string) $rank['playerId']);
            if (! $user) {
                continue;
            }

            $won = $rank['position'] === 1;

            $this->gameCompletionService->reportParticipation(
                user: $user,
                game: GameParticipation::GAME_TRIVIA,
                won: $won,
                xp: $won ? $xpForWinning : $xpForPlaying,
                roomId: $roomId,
            );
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

        $query = TriviaQuestion::where('is_active', true)
            ->whereNotIn('id', $usedIds);

        if ($room?->category) {
            // Intenta con la categoría de la sala primero
            $questionWithCat = (clone $query)->where('category', $room->category)->inRandomOrder()->first();
            $question = $questionWithCat ?? $query->inRandomOrder()->first();
        } else {
            $question = $query->inRandomOrder()->first();
        }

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
        $questionDto = new QuestionDTO(
            questionId: (string) $question->id,
            gameId: $gameId,
            questionNumber: $newState->currentQuestionIndex,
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
        );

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
