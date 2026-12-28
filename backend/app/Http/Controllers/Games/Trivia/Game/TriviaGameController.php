<?php

namespace App\Http\Controllers\Games\Trivia\Game;

use App\Domains\Games\Trivia\Actions\JoinRoomAction;
use App\Domains\Games\Trivia\Contracts\GameStateRepositoryInterface;
use App\Domains\Games\Trivia\Services\RoomService;
use App\Domains\Games\Trivia\Services\TriviaPlayerName;
use App\Domains\Games\Trivia\Services\TriviaPrivateRoomAccess;
use App\Domains\Games\Trivia\Services\TriviaRoomAccess;
use App\Exceptions\Domain\DomainException;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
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
    public function lobby(Request $request) : Response
    {
        $pgsql = DB::connection('pgsql_trivia');

        $search = $request->get('search', '');
        $category = $request->get('category', '');

        // ── Salas activas ─────────────────────────────────────────────────────
        // Las salas privadas solo las ve quien las creó o ya está inscrito; al
        // resto no se les muestra ni aparecen al buscar por código o categoría.
        $userId = (string) Auth::id();
        $visibleToUser = function($q) use ($userId) : void {
            $q->where('visibility', 'public')
                ->orWhere('host_id', $userId)
                ->orWhereIn('id', function($sub) use ($userId) : void {
                    $sub->select('room_id')
                        ->from('trivia_participants')
                        ->where('user_id', $userId)
                        ->whereNull('deleted_at')
                        ->where('status', '!=', 'abandoned');
                });
        };

        $query = $pgsql->table('trivia_rooms')
            ->whereNull('deleted_at')
            ->whereIn('status', ['waiting', 'playing'])
            ->where($visibleToUser)
            ->orderByRaw("CASE WHEN status = 'waiting' THEN 0 ELSE 1 END")
            ->orderBy('created_at', 'desc');

        if ($search !== '') {
            $query->where(function($q) use ($search) {
                $q->where('title', 'ilike', \App\Support\Search\SearchTerm::contains((string) $search))
                    ->orWhere('code', 'ilike', \App\Support\Search\SearchTerm::contains((string) $search))
                    ->orWhere('category', 'ilike', \App\Support\Search\SearchTerm::contains((string) $search));
            });
        }

        if ($category !== '') {
            $query->where('category', $category);
        }

        // Tope de salas por consulta: el lobby no se pagina y una lista enorme solo encarece la página y el cliente.
        $rooms = $query->limit(200)->select(
            'id',
            'code',
            'title',
            'description',
            'category',
            'status',
            'visibility',
            'game_mode_id',
            'max_players',
            'question_count',
            'time_per_question',
            'created_at',
            'entry_fee',
            'entry_currency_id',
            'prize_amount',
            'prize_type',
            'prize_currency_id',
        )->get();

        // ── Contar participantes reales desde trivia_participants ─────────────
        // current_players en trivia_rooms es denormalizado y puede estar desactualizado.
        // La fuente de verdad es trivia_participants (igual que waitingRoom).
        $roomIds = $rooms->pluck('id')->all();
        $participantCounts = [];
        if (! empty($roomIds)) {
            $participantCounts = $pgsql->table('trivia_participants')
                ->whereIn('room_id', $roomIds)
                ->whereNull('deleted_at')
                ->whereNotIn('status', ['abandoned'])
                ->selectRaw('room_id, COUNT(*) as cnt')
                ->groupBy('room_id')
                ->pluck('cnt', 'room_id')
                ->all();
        }

        // ── Resolver símbolos de moneda (cacheados 5 min, ver Currency::symbolsByIds) ──
        $currencyIds = collect($rooms)
            ->flatMap(fn ($r) => array_filter([$r->entry_currency_id, $r->prize_currency_id]))
            ->unique()
            ->values()
            ->all();

        $currencySymbols = \App\Models\Currency::symbolsByIds($currencyIds);

        // El frontend (Lobby.vue) espera 'game_mode' como código legible en
        // minúsculas ('free_for_all'|'teams'|'duel'), no el game_mode_id crudo
        // — se resuelve vía el catálogo (MySQL, cross-conexión con trivia_rooms
        // en Postgres, igual patrón que TriviaRoom::gameModeCode()).
        // El catálogo de modos casi no cambia: se recuerda unos minutos en vez de consultarlo en cada visita al lobby.
        $gameModeIds = collect($rooms)->pluck('game_mode_id')->filter()->unique()->values()->all();
        $gameModeCodes = empty($gameModeIds)
            ? []
            : array_intersect_key(
                Cache::remember('trivia:game-mode-codes', 300, fn () => \App\Models\Games\Common\GameMode\GameMode::query()
                    ->pluck('code', 'id')->map(fn ($code) => strtolower($code))->all()),
                array_flip(array_map('strval', $gameModeIds)),
            );

        $rooms = $rooms->map(function($room) use ($currencySymbols, $participantCounts, $gameModeCodes) {
            return array_merge((array) $room, [
                'current_players' => (int) ($participantCounts[$room->id] ?? 0),
                'entry_currency_symbol' => $room->entry_currency_id
                    ? ($currencySymbols[$room->entry_currency_id] ?? null)
                    : null,
                'prize_currency_symbol' => $room->prize_currency_id
                    ? ($currencySymbols[$room->prize_currency_id] ?? null)
                    : null,
                'game_mode' => $gameModeCodes[$room->game_mode_id] ?? 'free_for_all',
            ]);
        });

        // ── Categorías disponibles para filtro ────────────────────────────────
        $categories = $pgsql->table('trivia_rooms')
            ->whereNull('deleted_at')
            ->whereIn('status', ['waiting', 'playing'])
            ->where($visibleToUser)
            ->whereNotNull('category')
            ->distinct()
            ->orderBy('category')
            ->pluck('category')
            ->all();

        // ── Stats rápidas ─────────────────────────────────────────────────────
        // Un solo recorrido con conteos condicionales (antes eran tres consultas iguales).
        $counts = $pgsql->table('trivia_rooms')->whereNull('deleted_at')->whereIn('status', ['waiting', 'playing'])->where($visibleToUser)
            ->selectRaw("COUNT(*) FILTER (WHERE status = 'waiting') AS waiting, COUNT(*) FILTER (WHERE status = 'playing') AS playing, COUNT(*) AS total")
            ->first();
        $stats = ['waiting' => (int) ($counts->waiting ?? 0), 'playing' => (int) ($counts->playing ?? 0), 'total' => (int) ($counts->total ?? 0)];

        return Inertia::render('Games/Trivia/Lobby', [
            'rooms' => $rooms,
            'categories' => $categories,
            'stats' => $stats,
            'filters' => compact('search', 'category'),
        ]);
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
    public function waitingRoom(string $code) : Response|\Illuminate\Http\RedirectResponse
    {
        $roomService = app(RoomService::class);
        $user = Auth::user();

        $room = \App\Domains\Games\Trivia\Models\TriviaRoom::with('teams')
            ->where('code', $code)
            ->whereIn('status', ['waiting', 'playing'])
            ->firstOrFail();

        $roomId = (string) $room->id;
        $roomDto = $roomService->getRoom($roomId);

        // ── Jugadores desde trivia_participants (fuente de verdad — no Redis) ──
        $participants = DB::connection('pgsql_trivia')
            ->table('trivia_participants')
            ->where('room_id', $roomId)
            ->whereNull('deleted_at')
            ->whereNotIn('status', ['abandoned'])
            ->orderBy('registered_at')
            ->select('user_id', 'team_id', 'status', 'registered_at')
            ->get();

        $userIds = $participants->pluck('user_id')->all();
        $names = $userIds
            ? DB::table('users')
                ->whereIn('id', $userIds)
                ->select('id', DB::raw(TriviaPlayerName::sql() . ' as display_name'))
                ->get()->pluck('display_name', 'id')->all()
            : [];

        $initialPlayers = $participants->map(fn ($p) => [
            'id' => $p->user_id,
            'name' => $names[$p->user_id] ?? 'Jugador',
            'roomCode' => $roomDto->code,
            'joinedAt' => $p->registered_at
                ? \Carbon\Carbon::parse($p->registered_at)->toISOString()
                : null,
            'teamId' => $p->team_id,
        ])->values()->all();

        // ── Detectar si el usuario ya está inscrito ───────────────────────────
        $alreadyJoined = collect($initialPlayers)
            ->contains('id', (string) $user->id);

        // Llegó tarde (o recargó) con la partida ya empezada: directo al juego.
        if ($alreadyJoined && $room->status === 'playing' && ($gameId = $this->activeGameId($roomId))) {
            return redirect('/trivia/play/' . $gameId);
        }

        // ── Resolver monedas de entrada y wallets del usuario ────────────────
        // fee_by_currency = { currency_id => amount, ... } (multidivisa)
        // Fallback: entry_currency_id / entry_fee (legado, una sola moneda)
        $entryCurrencySymbol = null;
        $userWallet = null;
        $displayEntryFee = $room->entry_fee ? (float) $room->entry_fee : null;
        $feeByCurrency = $room->fee_by_currency; // array|null (cast en el modelo)

        // Recopilar todos los currency_ids relevantes para la sala
        $feeCurrencyIds = [];
        if (! empty($feeByCurrency) && is_array($feeByCurrency)) {
            $feeCurrencyIds = array_keys($feeByCurrency);
        } elseif ($room->entry_currency_id) {
            $feeCurrencyIds = [(string) $room->entry_currency_id];
        }

        // Cargar símbolos de moneda (cacheados 5 min, ver Currency::symbolsByIds)
        // y wallets del usuario en una sola pasada.
        $currencySymbols = [];
        $walletsByCurrency = [];
        if (! empty($feeCurrencyIds)) {
            $feeCurrencyIds = array_map('strval', $feeCurrencyIds);

            $currencySymbols = \App\Models\Currency::symbolsByIds($feeCurrencyIds);

            $userWallets = $user->wallets()
                ->whereIn('currency_id', $feeCurrencyIds)
                ->with('currency')
                ->get();

            foreach ($userWallets as $w) {
                $walletsByCurrency[(string) $w->currency_id] = $w;
            }
        }

        // Construir entryCurrencySymbol (primera moneda o la única)
        if (! empty($feeCurrencyIds)) {
            $firstId = $feeCurrencyIds[0];
            $entryCurrencySymbol = $currencySymbols[$firstId]
                ?? $walletsByCurrency[$firstId]?->currency?->symbol
                ?? null;
        }

        // Construir userWallet: para multidivisa se expone la primera wallet
        // que el usuario tiene; el frontend mostrará todas cuando haya varias.
        if (! empty($feeCurrencyIds)) {
            // Intentar encontrar cualquier wallet del usuario para estas monedas
            $matchedWallet = null;
            $matchedCurrency = null;
            foreach ($feeCurrencyIds as $cid) {
                if (isset($walletsByCurrency[$cid])) {
                    $matchedWallet = $walletsByCurrency[$cid];
                    $matchedCurrency = $cid;

                    break;
                }
            }

            $entryCurrencySymbol = $currencySymbols[$feeCurrencyIds[0]] ?? $entryCurrencySymbol;

            $userWallet = [
                'balance' => $matchedWallet ? (float) $matchedWallet->balance : 0.0,
                'symbol' => $matchedWallet?->currency?->symbol
                                ?? $currencySymbols[$matchedCurrency ?? $feeCurrencyIds[0]]
                                ?? '',
                'currencyId' => $matchedCurrency ?? $feeCurrencyIds[0],
                'found' => $matchedWallet !== null,
                // Wallets por moneda para que el frontend muestre el balance correcto
                // cuando la sala acepta múltiples monedas.
                'byCurrency' => collect($feeCurrencyIds)->mapWithKeys(function($cid) use ($walletsByCurrency, $currencySymbols, $feeByCurrency, $room) {
                    $w = $walletsByCurrency[$cid] ?? null;
                    $sym = $w?->currency?->symbol ?? $currencySymbols[$cid] ?? '';
                    $fee = $feeByCurrency ? (float) ($feeByCurrency[$cid] ?? 0) : (float) ($room->entry_fee ?? 0);

                    return [$cid => [
                        'balance' => $w ? (float) $w->balance : 0.0,
                        'symbol' => $sym,
                        'fee' => $fee,
                        'found' => $w !== null,
                    ]];
                })->all(),
            ];
        } else {
            // Sala sin moneda específica configurada: si tiene un costo base
            // (entry_fee / entry_fee_usd), se muestra convertido a la moneda
            // de la wallet activa del jugador (igual que en Bingo).
            $baseFeeUsd = (float) ($room->entry_fee_usd ?: $room->entry_fee ?? 0);

            if ($baseFeeUsd > 0) {
                $wallet = $user->wallets()
                    ->where('status', 'ACTIVE')
                    ->with('currency')
                    ->orderByDesc('balance')
                    ->first();

                if ($wallet) {
                    $exchangeRate = (float) \App\Models\ExchangeRate::where('currency_id', (string) $wallet->currency_id)
                        ->where('status', 'ACTIVE')
                        ->orderByDesc('created_at')
                        ->value('amount') ?: 1.0;

                    $convertedFee = round($baseFeeUsd * $exchangeRate, 2);

                    $entryCurrencySymbol = $wallet->currency?->symbol ?? '';
                    $displayEntryFee = $convertedFee;

                    $userWallet = [
                        'balance' => (float) $wallet->balance,
                        'symbol' => $wallet->currency?->symbol ?? '',
                        'currencyId' => (string) $wallet->currency_id,
                        'found' => true,
                    ];
                } else {
                    $userWallet = [
                        'balance' => 0.0,
                        'symbol' => '',
                        'currencyId' => null,
                        'found' => false,
                    ];
                }
            }
        }

        // ── Preparar datos de equipos si aplica ────────────────────────────────
        $teams = null;
        if ($room->usesTeams() && $room->teams) {
            $teams = $room->teams->map(fn ($t) => [
                'id' => $t->id,
                'name' => $t->name,
                'color' => $t->color,
                'icon' => $t->icon,
                'maxPlayers' => $t->max_players,
                'currentPlayers' => $t->current_players,
            ])->toArray();
        }

        return Inertia::render('Games/Trivia/WaitingRoom', [
            'room' => [
                'id' => (string) $roomDto->roomId,
                'code' => $room->code,
                'visibility' => $room->visibility ?? 'public',
                'title' => $roomDto->title,
                'description' => $room->description,
                'category' => $room->category ?? null,
                'hostId' => $roomDto->hostId,
                'status' => $roomDto->status,
                'maxPlayers' => $roomDto->maxPlayers,
                // Jugadores necesarios para iniciar (sin contar al anfitrión); 1 si no hay mínimo especial.
                'minPlayers' => app(\App\Domains\Games\Trivia\Services\TriviaRoomRules::class)->minPlayers($room),
                'currentPlayers' => count($initialPlayers),
                'questionCount' => $room->question_count,
                'timePerQuestion' => $room->time_per_question,
                'entryFee' => $displayEntryFee,
                'entryCurrencyId' => $room->entry_currency_id,
                'entryCurrencySymbol' => $entryCurrencySymbol,
                'feeByCurrency' => $room->fee_by_currency ?: null,
                'prizeAmount' => $room->prize_amount ? (float) $room->prize_amount : null,
                'prizeCurrencyId' => $room->prize_currency_id,
                'prizeType' => $room->prize_type,
                'scheduledAt' => $room->scheduled_at?->toISOString(),
                'createdAt' => $room->created_at->toISOString(),
                'updatedAt' => $room->updated_at->toISOString(),
            ],
            'teams' => $teams,
            'gameMode' => strtolower($room->gameModeCode() ?? 'free_for_all'),
            'initialPlayers' => $initialPlayers,
            'alreadyJoined' => $alreadyJoined,
            'currentUserId' => (string) $user->id,
            'userWallet' => $userWallet,
        ]);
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
