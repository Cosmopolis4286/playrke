<?php

namespace App\Http\Controllers\Games\Trivia\Game;

use App\Domains\Games\Trivia\Actions\JoinRoomAction;
use App\Domains\Games\Trivia\Services\TriviaPlayerName;
use App\Domains\Games\Trivia\Services\TriviaPrivateRoomAccess;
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
     */
    public function play(string $gameId, \App\Domains\Games\Trivia\Services\TriviaPlayPagePresenter $presenter) : Response|\Illuminate\Http\RedirectResponse
    {
        $result = $presenter->present($gameId, Auth::user());

        return isset($result['redirect'])
            ? redirect($result['redirect'])
            : Inertia::render('Games/Trivia/Play', $result['props']);
    }

    /**
     * Página de resultados del juego - "El Poder del Saber".
     * Ruta: GET /trivia/play/{gameId}/results
     */
    public function playResults(string $gameId, \App\Domains\Games\Trivia\Services\TriviaResultsPagePresenter $presenter) : Response
    {
        return Inertia::render('Games/Trivia/PlayResults', $presenter->present($gameId, Auth::user()));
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
