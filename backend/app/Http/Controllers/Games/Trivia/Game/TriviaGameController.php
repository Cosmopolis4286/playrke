<?php

namespace App\Http\Controllers\Games\Trivia\Game;

use App\Domains\Games\Trivia\Actions\JoinRoomAction;
use App\Domains\Games\Trivia\Contracts\GameStateRepositoryInterface;
use App\Domains\Games\Trivia\Services\TriviaPlayerName;
use App\Domains\Games\Trivia\Services\TriviaPrivateRoomAccess;
use App\Domains\Games\Trivia\Services\TriviaRoomAccess;
use App\Exceptions\Domain\DomainException;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Throwable;

/**
 * Controlador de juego de Trivia.
 *
 * Responsabilidades:
 * - Manejar la lógica del juego para los jugadores
 * - Gestionar la participación en salas
 * - Controlar el flujo del juego individual
 *
 * NO contiene lógica de administración ni reportes.
 */
final class TriviaGameController extends Controller
{
    /**
     * Unirse a una sala de trivia.
     * POST /trivia-game/room/{id}/join
     */
    public function join(Request $request, string $id) : \Illuminate\Http\JsonResponse|\Illuminate\Http\RedirectResponse
    {
        $user = Auth::user();
        $joinAction = app(JoinRoomAction::class);

        $room = \App\Domains\Games\Trivia\Models\TriviaRoom::findOrFail($id);

        if (! in_array($room->status, ['waiting', 'playing'])) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => 'La sala ya no está disponible.'], 422)
                : back()->with('error', 'La sala ya no está disponible.');
        }

        $roomId = (string) $room->id;
        $userId = (string) $user->id;
        $displayName = TriviaPlayerName::forUser($user);

        // Verificar si ya está registrado (respuesta rápida, sin cobro)
        $alreadyJoined = DB::connection('pgsql_trivia')
            ->table('trivia_participants')
            ->where('room_id', $roomId)
            ->where('user_id', $userId)
            ->whereNull('deleted_at')
            ->whereNotIn('status', ['abandoned'])
            ->exists();

        if ($alreadyJoined) {
            return $request->expectsJson()
                ? response()->json([
                    'success' => true,
                    'already_joined' => true,
                    'player' => ['id' => $userId, 'name' => $displayName, 'roomCode' => $room->code],
                ])
                : redirect()->route('trivia.room.wait', ['code' => $room->code]);
        }

        // Validar equipo si el modo lo requiere
        // Sala privada: el código es la invitación. Quien ya estaba inscrito
        // pasó antes; el anfitrión y los administradores entran siempre.
        try {
            app(TriviaPrivateRoomAccess::class)->assertCanJoin($room, $user, $request->input('code'));
        } catch (DomainException $e) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $e->getMessage()], $e->httpStatus())
                : back()->with('error', $e->getMessage());
        }

        $teamId = $request->input('team_id') ?: null;
        if ($room->usesTeams() && ! $teamId) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => 'Debes seleccionar un equipo para unirte.'], 422)
                : back()->with('error', 'Debes seleccionar un equipo para unirte.');
        }

        try {
            $result = $joinAction->execute($roomId, $userId, $displayName, [], $teamId);

            return $request->expectsJson()
                ? response()->json([
                    'success' => true,
                    'already_joined' => false,
                    'player' => ['id' => $userId, 'name' => $displayName, 'roomCode' => $room->code],
                    'team_id' => $result['team_id'] ?? null,
                    'message' => $result['message'] ?? 'Te has unido a la sala exitosamente.',
                    'warning' => $result['warning'] ?? null,
                ])
                : redirect()->route('trivia.room.wait', ['code' => $room->code]);
        } catch (DomainException $e) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $e->getMessage()], $e->httpStatus())
                : back()->with('error', $e->getMessage());
        } catch (RuntimeException $e) {
            $status = str_contains($e->getMessage(), 'Saldo insuficiente') ? 402 : 422;

            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $e->getMessage()], $status)
                : back()->with('error', $e->getMessage());
        } catch (Throwable $e) {
            // No asumir que la inscripción se guardó: errores de BD o de wallet
            // deben fallar explícitamente. Fallos de Redis/broadcast tras persistir
            // se gestionan dentro de JoinRoomAction.
            \Illuminate\Support\Facades\Log::error(
                '[TriviaGameController@join] Registration failed.',
                ['room_id' => $roomId, 'user_id' => $userId, 'exception' => $e],
            );

            return $request->expectsJson()
                ? response()->json([
                    'success' => false,
                    'message' => 'No se pudo completar la inscripción. Inténtalo nuevamente.',
                ], 500)
                : back()->with('error', 'No se pudo completar la inscripción. Inténtalo nuevamente.');
        }
    }

    /**
     * "Tengo un código": lleva a la sala de espera de la sala con ese código.
     * POST /trivia/join-code
     */
    public function joinByCode(Request $request) : \Illuminate\Http\RedirectResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'max:32']]);

        try {
            $room = app(TriviaPrivateRoomAccess::class)->resolveByCode(Auth::user(), $validated['code']);
        } catch (DomainException $e) {
            return back()->withErrors(['code' => $e->getMessage()]);
        }

        return redirect()->route('trivia.room.wait', ['code' => $room->code]);
    }

    /**
     * Display the trivia lobby for players.
     * Muestra todas las salas en espera/jugando, agrupadas por categoría.
     * GET /trivia/lobby
     */
    public function lobby(Request $request, \App\Domains\Games\Trivia\Services\TriviaLobbyPresenter $presenter) : Response
    {
        return Inertia::render('Games/Trivia/Lobby', $presenter->present(
            (string) Auth::id(),
            (string) $request->get('search', ''),
            (string) $request->get('category', ''),
        ));
    }

    /**
     * Página de juego activo - "El Poder del Saber".
     * Ruta: GET /trivia/play/{gameId}
     *
     * La pregunta activa se obtiene de Redis (GameStateRepository) — no de BD.
     * La BD solo persiste datos finales; el estado en tiempo real vive en Redis.
     */
    public function play(string $gameId) : Response|\Illuminate\Http\RedirectResponse
    {
        $user = Auth::user();
        $pgsql = DB::connection('pgsql_trivia');

        $game = $pgsql->table('trivia_games')
            ->where('id', $gameId)
            ->first();

        // Un jugador que recarga (o cuyo cliente se resincroniza tras perder el
        // evento de fin) después de terminada la partida va a los resultados
        // en vez de chocar con un 404.
        if ($game && $game->status === 'finished') {
            return redirect()->route('trivia.play.results', $gameId);
        }

        if (! $game || ! in_array($game->status, ['playing', 'active', 'paused'], true)) {
            abort(404, 'Juego no encontrado');
        }

        // Solo los inscritos (y admin/anfitrión) ven la partida en curso: quien no pagó la entrada
        // no puede mirar la pregunta abierta para pasársela a quien sí juega.
        abort_unless(app(TriviaRoomAccess::class)->canAccessGame($user, $gameId), 404, 'Juego no encontrado');

        $room = $pgsql->table('trivia_rooms')
            ->where('id', $game->room_id)
            ->first();

        // ── Pote: prize_amount fijo o calculado desde entradas ────────────────
        $potAmount = $room->prize_amount > 0
            ? (float) $room->prize_amount
            : (float) (($room->entry_fee ?? 0) * ($game->player_count ?? 0));

        // ── Pregunta activa desde Redis ───────────────────────────────────────
        $stateRepo = app(GameStateRepositoryInterface::class);
        $questionData = $stateRepo->getCurrentQuestion($gameId);
        $gameState = $stateRepo->getState($gameId);

        $question = null;
        $myAnswer = null;
        $reveal = null;
        // Puntos de la pregunta en curso aún no revelada: se descuentan del
        // puntaje mostrado para que su salto no delate si se acertó.
        $pendingPoints = 0;
        if ($questionData) {
            $options = $questionData['options'] ?? [];
            if (is_string($options)) {
                $options = json_decode($options, true) ?? [];
            }
            $questionId = (string) ($questionData['question_id'] ?? $questionData['id'] ?? '');
            $timeLimit = (int) ($questionData['time_limit_seconds'] ?? $room->time_per_question ?? 20);
            $startedAtMs = isset($questionData['server_timestamp_ms']) ? (int) round((float) $questionData['server_timestamp_ms']) : null;
            $correctIndex = (int) ($questionData['correct_answer'] ?? $questionData['correct_option_index'] ?? 0);
            $explanation = filled($questionData['explanation'] ?? null) ? (string) $questionData['explanation'] : null;
            $closedAtMs = ! empty($questionData['closed_at_ms']) ? (int) round((float) $questionData['closed_at_ms']) : null;

            $question = [
                'id' => $questionId,
                'text' => $questionData['question_text'] ?? $questionData['text'] ?? '',
                'image' => $questionData['image_url'] ?? null,
                'options' => $options,
                'timeLimit' => $timeLimit,
                'category' => $questionData['category'] ?? null,
                'startedAtMs' => $startedAtMs,
                // Vencimiento personal: incluye el bonus de extra_time si este
                // jugador lo activó para la pregunta en curso.
                'deadlineMs' => $startedAtMs !== null
                    ? $startedAtMs + $timeLimit * 1000
                        + app(\App\Domains\Games\Trivia\Services\TriviaPowerUpService::class)
                            ->extraTimeBonusMs($gameId, (string) $user->id, $questionId)
                    : null,
            ];

            // Respuesta ya enviada a esta pregunta: tras recargar la página el
            // jugador ve su resultado en vez de una pregunta "nueva" que el
            // servidor le rechazaría con 409.
            $answer = $pgsql->table('trivia_answers')
                ->where('game_id', $gameId)
                ->where('player_id', (string) $user->id)
                ->where('question_id', $questionId)
                ->whereNull('deleted_at')
                ->first();

            if ($answer) {
                $myAnswer = [
                    'question_id' => $questionId,
                    'selected_option_index' => (int) $answer->selected_option_index,
                    'is_late' => (bool) ($answer->is_late ?? false),
                ];

                // El resultado solo se revela con la pregunta cerrada; antes
                // permitiría pasarle la respuesta a quien aún no responde.
                if ($closedAtMs !== null) {
                    $myAnswer += [
                        'is_correct' => (bool) $answer->is_correct,
                        'points_earned' => (int) $answer->points_earned,
                        'correct_option_index' => $correctIndex,
                    ];
                } else {
                    $pendingPoints = (int) $answer->points_earned;
                }
            }

            // Pregunta ya cerrada (fase de revelación) al cargar la página.
            if ($closedAtMs !== null) {
                $stats = \App\Domains\Games\Trivia\Services\TriviaQuestionStats::forQuestion($gameId, $questionId, count($options));
                $reveal = [
                    'question_id' => $questionId,
                    'correct_option_index' => $correctIndex,
                    'distribution' => $stats['distribution'],
                    'answered_count' => $stats['answered'],
                    'player_count' => count($gameState?->playerIds ?? []),
                    'next_question_at_ms' => $closedAtMs + \App\Domains\Games\Trivia\Services\GameEngineService::revealSecondsFor($explanation) * 1000,
                    'explanation' => $explanation,
                ];
            }
        }

        $currentQuestionIndex = $gameState?->currentQuestionIndex ?? ($game->current_question_index ?? 0);
        $totalQuestions = $gameState?->totalQuestions ?? ($room->question_count ?? 10);

        // ── Power-ups disponibles del jugador (null si la sala no los habilita) ──
        $participant = $pgsql->table('trivia_participants')
            ->where('room_id', $room->id)
            ->where('user_id', (string) $user->id)
            ->whereNull('deleted_at')
            ->first();

        $powerUps = null;
        if ($participant && $participant->power_ups) {
            $total = json_decode($participant->power_ups, true) ?? [];
            $used = json_decode($participant->power_ups_used ?? '[]', true) ?? [];
            $powerUps = collect($total)->mapWithKeys(fn ($count, $type) => [
                $type => max(0, (int) $count - (int) ($used[$type] ?? 0)),
            ])->all();
        }

        // ── Trivia Battle: estado propio (null en salas clásicas o con el modo apagado) ──
        $battleService = app(\App\Domains\Games\Trivia\Services\TriviaBattleService::class);
        $battle = $battleService->isBattleRoom((string) $room->id)
            ? $battleService->snapshotFor($gameId, (string) $room->id, (string) $user->id, $currentQuestionIndex, $questionData)
            : null;

        return Inertia::render('Games/Trivia/Play', [
            'battle' => $battle,
            'room' => [
                'id' => (string) $room->id,
                'code' => $room->code,
                'title' => $room->title,
                'potAmount' => $potAmount,
                'currentPlayers' => $game->player_count ?? 0,
                'maxPlayers' => $room->max_players ?? 100,
            ],
            'game' => [
                'id' => $gameId,
                'currentQuestion' => $currentQuestionIndex,
                'totalQuestions' => $totalQuestions,
                'isPaused' => $game->status === 'paused',
            ],
            'question' => $question,
            'myAnswer' => $myAnswer,
            'reveal' => $reveal,
            'score' => (int) ($pgsql->table('trivia_scores')
                ->where('game_id', $gameId)
                ->where('player_id', (string) $user->id)
                ->value('final_score') ?? 0) - $pendingPoints,
            // Reloj del servidor al renderizar: el cliente estima su desfase
            // y cuenta hacia deadlineMs con la hora del servidor.
            'serverNowMs' => (int) round(microtime(true) * 1000),
            'player' => [
                'id' => (string) $user->id,
                'name' => TriviaPlayerName::forUser($user),
                'avatar' => $user->avatar ?? null,
            ],
            'powerUps' => $powerUps,
            // El host puede pausar/reanudar manualmente (TriviaRoomPolicy::start,
            // misma regla que iniciar la partida) — admins también cuentan aunque
            // no sean el host_id exacto. $room aquí es un stdClass (query builder
            // crudo), no el modelo Eloquent que la Policy espera, así que se
            // recarga como TriviaRoom en vez de forzar Gate sobre un stdClass.
            'isHost' => app(\App\Domains\Games\Trivia\Policies\TriviaRoomPolicy::class)
                ->start($user, \App\Domains\Games\Trivia\Models\TriviaRoom::findOrFail($room->id)),
        ]);
    }

    /**
     * Página de resultados del juego - "El Poder del Saber".
     * Muestra el desempeño del jugador y la clasificación final.
     * Ruta: GET /trivia/play/{gameId}/results
     */
    public function playResults(string $gameId) : Response
    {
        $user = Auth::user();
        $pgsql = DB::connection('pgsql_trivia');

        // Obtener información del juego
        $game = $pgsql->table('trivia_games')
            ->where('id', $gameId)
            ->first();

        if (! $game) {
            abort(404, 'Juego no encontrado');
        }

        abort_unless(app(TriviaRoomAccess::class)->canViewResults($user, $gameId), 404, 'No participaste en esta partida.');

        // Obtener información de la sala
        $room = $pgsql->table('trivia_rooms')
            ->where('id', $game->room_id)
            ->first();

        // Obtener score del jugador actual
        $playerScore = $pgsql->table('trivia_scores')
            ->where('game_id', $gameId)
            ->where('player_id', (string) $user->id)
            ->first();

        // Obtener todos los scores para el ranking. El orden es la `position`
        // que GameEngineService::finishGame() calculó y con la que se pagaron
        // los premios (aciertos, tiempo, racha, inscripción); antes se ordenaba
        // por puntaje y el jugador podía verse 1º sin haber ganado el premio.
        $allScores = $pgsql->table('trivia_scores')
            ->where('game_id', $gameId)
            ->orderByRaw('position IS NULL')
            ->orderBy('position')
            ->orderBy('final_score', 'desc')
            ->orderBy('correct_answers', 'desc')
            ->get();

        // Calcular ranking del jugador
        $playerRank = 0;
        $totalPlayers = $allScores->count();

        foreach ($allScores as $index => $score) {
            if ($score->player_id === (string) $user->id) {
                $playerRank = $index + 1;

                break;
            }
        }

        // Obtener nombres de jugadores
        $playerIds = $allScores->pluck('player_id')->unique()->all();
        $playerNames = [];
        if (! empty($playerIds)) {
            $playerNames = DB::table('users')
                ->whereIn('id', $playerIds)
                ->select('id', DB::raw(TriviaPlayerName::sql() . ' as display_name'))
                ->get()
                ->pluck('display_name', 'id')
                ->all();
        }

        // Construir top players (top 10)
        $topPlayers = $allScores->take(10)->map(function($score, $index) use ($playerNames, $user) {
            return [
                'position' => $index + 1,
                'name' => $playerNames[$score->player_id] ?? 'Jugador',
                'score' => $score->final_score ?? 0,
                'correctAnswers' => $score->correct_answers ?? 0,
                'isCurrentPlayer' => $score->player_id === (string) $user->id,
            ];
        })->all();

        // Leer premio ganado desde trivia_participants (actualizado por PrizeDistributionService)
        $participantData = $pgsql->table('trivia_participants')
            ->where('room_id', $game->room_id)
            ->where('user_id', (string) $user->id)
            ->first();

        $wonPrize = $participantData && $participantData->prize_won > 0
            ? (float) $participantData->prize_won
            : null;

        $battleService = app(\App\Domains\Games\Trivia\Services\TriviaBattleService::class);

        return Inertia::render('Games/Trivia/PlayResults', [
            'battle' => $battleService->isBattleRoom((string) $game->room_id)
                ? $battleService->summaryFor($gameId, (string) $user->id)
                : null,
            'game' => [
                'id' => $gameId,
                'roomTitle' => $room->title,
                'totalQuestions' => $room->question_count ?? 10,
                'correctAnswers' => $playerScore->correct_answers ?? 0,
                'finalScore' => $playerScore->final_score ?? 0,
                'rank' => $playerRank,
                'totalPlayers' => $totalPlayers,
                'wonPrize' => $wonPrize,
                // Distingue "no ganaste" de "esta sala no tenía premio": en una
                // sala gratuita el mensaje de "sin premio" no aplica.
                'hasPrize' => (float) ($room->prize_amount ?? 0) > 0 || (float) ($room->entry_fee ?? 0) > 0,
            ],
            'player' => [
                'id' => (string) $user->id,
                'name' => TriviaPlayerName::forUser($user),
                'avatar' => $user->avatar ?? null,
            ],
            'topPlayers' => $topPlayers,
        ]);
    }

    /**
     * Estado de sala en JSON para polling desde WaitingRoom: respaldo cuando
     * el evento en tiempo real de inicio no llega (conexión caída, llegó
     * tarde). Incluye el juego en curso para redirigir al participante y los
     * estados terminales para avisarle si la sala se canceló.
     * Ruta: GET /trivia/room/{code}/state
     */
    public function roomState(Request $request, string $code) : \Illuminate\Http\JsonResponse
    {
        $pgsql = DB::connection('pgsql_trivia');

        // Tres consultas por índice (sala por código, inscripción propia, partida en curso): el coste grande del sondeo
        // era la lista completa de jugadores, que ya no viaja (cada jugador de la sala preguntaba cada 8 s).
        $roomModel = \App\Domains\Games\Trivia\Models\TriviaRoom::where('code', $code)->firstOrFail();
        $room = [
            'id' => (string) $roomModel->id,
            'status' => $roomModel->status,
            'scheduledAt' => $roomModel->scheduled_at?->toISOString(),
        ];

        // Solo el estado de quien pregunta: si está inscrito, a él le corresponde entrar a la partida.
        $isParticipant = $pgsql->table('trivia_participants')
            ->where('room_id', $room['id'])->where('user_id', (string) Auth::id())
            ->whereNull('deleted_at')->whereNotIn('status', ['abandoned'])
            ->exists();

        $response = [
            'status' => $room['status'],
            'scheduledAt' => $room['scheduledAt'],
            // Solo a quien está inscrito: es quien debe entrar a la partida.
            'gameId' => $isParticipant ? $this->activeGameId($room['id']) : null,
        ];

        // La lista de jugadores ya no viaja en cada sondeo (era O(jugadores) por jugador): solo si se pide
        // (`?players=1`, p. ej. al perderse avisos de entrada en una ráfaga grande).
        if ($request->boolean('players')) {
            $participants = $pgsql->table('trivia_participants')
                ->where('room_id', $room['id'])->whereNull('deleted_at')->whereNotIn('status', ['abandoned'])
                ->select('user_id', 'status', 'registered_at')->get();

            $userIds = $participants->pluck('user_id')->all();
            $names = $userIds
                ? DB::table('users')->whereIn('id', $userIds)
                    ->select('id', DB::raw(TriviaPlayerName::sql() . ' as display_name'))
                    ->get()->pluck('display_name', 'id')->all()
                : [];

            $response['players'] = $participants->map(fn ($p) => [
                'id' => $p->user_id,
                'name' => $names[$p->user_id] ?? 'Jugador',
                'roomCode' => $code,
                'joinedAt' => $p->registered_at ? \Carbon\Carbon::parse($p->registered_at)->toISOString() : null,
            ])->values()->all();
        }

        return response()->json($response);
    }

    /**
     * Sala de espera de una sala específica (WaitingRoom).
     * Ruta: GET /trivia/room/{code}/lobby
     */
    public function waitingRoom(string $code, \App\Domains\Games\Trivia\Services\TriviaWaitingRoomPresenter $presenter) : Response|\Illuminate\Http\RedirectResponse
    {
        $result = $presenter->present($code, Auth::user());

        return isset($result['redirect'])
            ? redirect($result['redirect'])
            : Inertia::render('Games/Trivia/WaitingRoom', $result['props']);
    }

    /** Partida en curso de la sala, si la hay. */
    private function activeGameId(string $roomId) : ?string
    {
        $gameId = \App\Domains\Games\Trivia\Models\TriviaGame::where('room_id', $roomId)
            ->whereIn('status', ['playing', 'paused'])
            ->latest('started_at')
            ->value('id');

        return $gameId !== null ? (string) $gameId : null;
    }
}
