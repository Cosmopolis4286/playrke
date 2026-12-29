<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Stop;

use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Domains\Games\Stop\Exceptions\StopException;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Services\StopCategoryCatalog;
use App\Domains\Games\Stop\Services\StopGameRunner;
use App\Domains\Games\Stop\Services\StopGameService;
use App\Domains\Games\Stop\Services\StopHealth;
use App\Domains\Games\Stop\Services\StopHostingRules;
use App\Domains\Games\Stop\Services\StopLobby;
use App\Domains\Games\Stop\Services\StopPracticeService;
use App\Domains\Games\Stop\Services\StopRematchService;
use App\Domains\Games\Stop\Services\StopRoomCode;
use App\Domains\Games\Stop\Services\StopRoomModeration;
use App\Domains\Games\Stop\Services\StopSpectating;
use App\Domains\Games\Stop\Services\StopStatePresenter;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** Salas y partidas de Stop: crear, entrar por código, empezar y consultar el estado. */
final class StopGameController extends Controller
{
    public function __construct(
        private readonly StopGameService $games,
        private readonly StopGameRunner $runner,
        private readonly StopStatePresenter $presenter,
        private readonly StopLobby $lobby,
        private readonly StopRematchService $rematches,
        private readonly StopSpectating $spectating,
        private readonly StopPracticeService $practice,
        private readonly StopHostingRules $hosting,
        private readonly StopRoomModeration $moderation,
        private readonly StopCategoryCatalog $categories,
    ) {
    }

    /** El anfitrión cancela su sala en espera. */
    public function cancel(string $gameId) : JsonResponse
    {
        $game = StopGame::query()->findOrFail($gameId);
        $room = StopRoom::query()->findOrFail($game->room_id);
        if ((string) $room->host_id !== (string) Auth::id()) {
            throw StopException::notHostFor($game->hasPlayer((string) Auth::id()));
        }

        $this->games->cancel($game);

        return response()->json(['success' => true]);
    }

    /** Salud de Stop para el panel de administración. */
    public function health(StopHealth $health) : JsonResponse
    {
        return response()->json(['success' => true] + $health->snapshot());
    }

    public function join(Request $request) : JsonResponse
    {
        $code = strtoupper($request->validate(['code' => ['required', 'string', 'max:12']])['code']);

        $room = StopRoom::query()->where('code', $code)->where('status', StopGameStatus::WAITING->value)->first();
        $game = $room ? StopGame::query()->where('room_id', $room->id)->where('status', StopGameStatus::WAITING->value)->latest('id')->first() : null;
        if (! $game) {
            throw StopException::roomNotFound();
        }

        $this->games->join($game, (string) Auth::id());

        return response()->json(['success' => true, 'game_id' => (string) $game->id]);
    }

    /** Entrar a una sala pública desde el lobby. Una sala privada responde 404 (no revela que existe). */
    public function joinPublic(string $gameId) : JsonResponse
    {
        $game = StopGame::query()->find($gameId);
        $room = $game ? StopRoom::query()->find($game->room_id) : null;
        if (! $game || ! $room || $room->visibility !== 'public') {
            throw StopException::roomNotFound();
        }

        $this->games->join($game, (string) Auth::id());

        return response()->json(['success' => true, 'game_id' => (string) $game->id]);
    }

    /** Un jugador de la partida terminada entra a la revancha. */
    public function joinRematch(string $gameId) : JsonResponse
    {
        $new = $this->rematches->join(StopGame::query()->findOrFail($gameId), (string) Auth::id());

        return response()->json(['success' => true, 'game_id' => (string) $new->id]);
    }

    /** El anfitrión de una partida terminada crea la revancha (mismos ajustes, sala nueva). Misma restricción de rol que crear sala. */
    /** El anfitrión expulsa a un jugador de su sala mientras espera. El expulsado no puede volver a entrar a esa sala. */
    public function kick(string $gameId, string $userId) : JsonResponse
    {
        $this->moderation->remove(StopGame::query()->findOrFail($gameId), (string) Auth::id(), $userId, asStaff: false);

        return response()->json(['success' => true]);
    }

    /** Un jugador sale de la sala (el anfitrión pasa la sala al siguiente) o abandona la partida en curso. */
    public function leave(string $gameId) : JsonResponse
    {
        $game = StopGame::query()->findOrFail($gameId);

        $this->games->leave($game, (string) Auth::id());

        return response()->json(['success' => true]);
    }

    /**
     * Salas públicas abiertas, con búsqueda (`q`: título o nombre de usuario del anfitrión), filtro de idioma y paginación.
     * El cliente la consulta al cambiar el filtro o la página y, como respaldo, cada pocos segundos.
     */
    public function lobby(Request $request) : JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:40'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:' . StopLobby::LIMIT],
        ]);
        $locale = $request->query('locale');
        $locale = is_string($locale) && in_array($locale, (array) config('stop.locales'), true) ? $locale : null;

        return response()->json(['success' => true, 'live' => $this->lobby->liveRooms((string) Auth::id())] + $this->lobby->openRooms(
            $locale,
            (string) Auth::id(),
            $data['q'] ?? null,
            (int) ($data['page'] ?? 1),
            (int) ($data['per_page'] ?? StopLobby::PER_PAGE),
        ));
    }

    /** Modo práctica: el jugador juega solo contra bots (no cuenta para el ranking). Si ya tiene una abierta, la reanuda. */
    public function practice(Request $request) : JsonResponse
    {
        if (! config('stop.practice.enabled')) {
            throw StopException::notInGame();
        }
        $cfg = (array) config('stop.rooms');
        $data = $request->validate([
            'bots' => ['nullable', 'integer', 'min:1', 'max:' . (int) config('stop.practice.max_bots')],
            'level' => ['nullable', 'in:' . implode(',', array_keys((array) config('stop.practice.levels')))],
            'rounds_count' => ['nullable', 'integer', 'min:' . $cfg['rounds']['min'], 'max:' . $cfg['rounds']['max']],
            'categories_per_round' => ['nullable', 'integer', 'min:' . $cfg['categories_per_round']['min'], 'max:' . $cfg['categories_per_round']['max']],
            'round_seconds' => ['nullable', 'integer', 'min:' . $cfg['round_seconds']['min'], 'max:' . $cfg['round_seconds']['max']],
            'hard_letters' => ['nullable', 'boolean'],
            'locale' => ['nullable', 'string', Rule::in((array) config('stop.locales'))],
        ]);

        $game = $this->practice->start((string) Auth::id(), [
            'bots' => (int) ($data['bots'] ?? 2),
            'level' => $data['level'] ?? 'normal',
            'rounds_count' => (int) ($data['rounds_count'] ?? 3),
            'categories_per_round' => (int) ($data['categories_per_round'] ?? 5),
            'round_seconds' => (int) ($data['round_seconds'] ?? $cfg['round_seconds']['default']),
            'locale' => $data['locale'] ?? config('stop.default_locale'),
            'hard_letters' => (bool) ($data['hard_letters'] ?? false),
        ]);

        return response()->json(['success' => true, 'game_id' => (string) $game->id], 201);
    }

    public function rematch(string $gameId) : JsonResponse
    {
        $new = $this->rematches->create(StopGame::query()->findOrFail($gameId), (string) Auth::id());

        return response()->json(['success' => true, 'game_id' => (string) $new->id], 201);
    }

    /**
     * Estado para pintar o re-sincronizar al reconectar. Jugadores y anfitrión; además, quien mire una partida pública en
     * curso (modo espectador: `viewer` = spectator, sin nada propio ni el código de la sala).
     */
    public function show(string $gameId) : JsonResponse
    {
        $game = StopGame::query()->findOrFail($gameId);
        $userId = (string) Auth::id();
        $isHost = StopRoom::query()->whereKey($game->room_id)->where('host_id', $userId)->exists();
        $isPlayer = StopPlayer::query()->where(['game_id' => $game->id, 'user_id' => $userId])->exists();

        if (! $isHost && ! $isPlayer && ! $this->spectating->canWatch($game)) {
            throw StopException::notInGame();
        }

        $viewer = $isHost ? 'host' : ($isPlayer ? 'player' : 'spectator');

        return response()->json(['success' => true, 'viewer' => $viewer] + $this->presenter->snapshot($game, $userId, now()));
    }

    public function start(string $gameId) : JsonResponse
    {
        $game = StopGame::query()->findOrFail($gameId);
        $room = StopRoom::query()->findOrFail($game->room_id);
        if ((string) $room->host_id !== (string) Auth::id()) {
            throw StopException::notHostFor($game->hasPlayer((string) Auth::id()));
        }

        $round = $this->runner->start($game);

        return response()->json(['success' => true, 'round_id' => (string) $round->id]);
    }

    public function store(Request $request) : JsonResponse
    {
        $cfg = (array) config('stop.rooms');
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'visibility' => ['nullable', 'in:public,private'],
            'max_players' => ['nullable', 'integer', 'min:' . $cfg['min_players'], 'max:' . $cfg['max_players']],
            'rounds_count' => ['nullable', 'integer', 'min:' . $cfg['rounds']['min'], 'max:' . $cfg['rounds']['max']],
            'categories_per_round' => ['nullable', 'integer', 'min:' . $cfg['categories_per_round']['min'], 'max:' . $cfg['categories_per_round']['max']],
            'round_seconds' => ['nullable', 'integer', 'min:' . $cfg['round_seconds']['min'], 'max:' . $cfg['round_seconds']['max']],
            'hard_letters' => ['nullable', 'boolean'],
            'locale' => ['nullable', 'string', Rule::in((array) config('stop.locales'))],
            'category_slugs' => ['nullable', 'array', 'max:60'],
            'category_slugs.*' => ['string', 'max:60'],
        ]);

        $user = $request->user();
        $this->hosting->assertCanOpenRoom($user);

        $locale = $data['locale'] ?? config('stop.default_locale');
        $perRound = (int) ($data['categories_per_round'] ?? $cfg['categories_per_round']['default']);
        $categoryIds = $this->categories->resolve($data['category_slugs'] ?? null, (string) $locale, $perRound);

        $room = StopRoom::create($this->hosting->constrain($user, [
            'category_ids' => $categoryIds,
            'code' => StopRoomCode::generate(),
            'title' => $this->hosting->title($user, $data['title']),
            'host_id' => Auth::id(),
            'locale' => $data['locale'] ?? config('stop.default_locale'),
            'visibility' => $data['visibility'] ?? 'public',
            'max_players' => $data['max_players'] ?? 20,
            'rounds_count' => $data['rounds_count'] ?? $cfg['rounds']['default'],
            'categories_per_round' => $data['categories_per_round'] ?? $cfg['categories_per_round']['default'],
            'round_seconds' => $data['round_seconds'] ?? $cfg['round_seconds']['default'],
            'grace_seconds' => $cfg['grace_seconds'],
            'hard_letters' => (bool) ($data['hard_letters'] ?? false),
        ]));
        $game = $this->games->createGame($room);
        // El anfitrión entra en la misma petición: una sala nunca queda sin su anfitrión jugando.
        $this->games->join($game, (string) Auth::id());

        return response()->json(['success' => true, 'game_id' => (string) $game->id, 'code' => $room->code], 201);
    }
}
