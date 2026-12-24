<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Stop;

use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Services\StopGameRunner;
use App\Domains\Games\Stop\Services\StopGameService;
use App\Domains\Games\Stop\Services\StopLobby;
use App\Domains\Games\Stop\Services\StopStatePresenter;
use App\Exceptions\Domain\DomainException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use RuntimeException;

/** Salas y partidas de Stop: crear, entrar por código, empezar y consultar el estado. */
final class StopGameController extends Controller
{
    private const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(
        private readonly StopGameService $games,
        private readonly StopGameRunner $runner,
        private readonly StopStatePresenter $presenter,
        private readonly StopLobby $lobby,
    ) {
    }

    public function join(Request $request) : JsonResponse
    {
        $code = strtoupper($request->validate(['code' => ['required', 'string', 'max:12']])['code']);

        $room = StopRoom::query()->where('code', $code)->where('status', StopGameStatus::WAITING->value)->first();
        $game = $room ? StopGame::query()->where('room_id', $room->id)->where('status', StopGameStatus::WAITING->value)->latest('id')->first() : null;
        if (! $game) {
            return response()->json(['success' => false, 'message' => 'No hay una sala abierta con ese código.'], 404);
        }

        try {
            $this->games->join($game, (string) Auth::id());
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->httpStatus());
        }

        return response()->json(['success' => true, 'game_id' => (string) $game->id]);
    }

    /** Entrar a una sala pública desde el lobby. Una sala privada responde 404 (no revela que existe). */
    public function joinPublic(string $gameId) : JsonResponse
    {
        $game = StopGame::query()->find($gameId);
        $room = $game ? StopRoom::query()->find($game->room_id) : null;
        if (! $game || ! $room || $room->visibility !== 'public') {
            return response()->json(['success' => false, 'message' => 'No hay una sala abierta con ese código.'], 404);
        }

        try {
            $this->games->join($game, (string) Auth::id());
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->httpStatus());
        }

        return response()->json(['success' => true, 'game_id' => (string) $game->id]);
    }

    /** Salas públicas abiertas (para el lobby; el cliente la consulta cada pocos segundos). */
    public function lobby(Request $request) : JsonResponse
    {
        $locale = $request->query('locale');
        $locale = is_string($locale) && in_array($locale, (array) config('stop.locales'), true) ? $locale : null;

        return response()->json(['success' => true, 'rooms' => $this->lobby->openRooms($locale, (string) Auth::id())]);
    }

    /** Estado para pintar o re-sincronizar al reconectar. Solo jugadores y anfitrión. */
    public function show(string $gameId) : JsonResponse
    {
        $game = StopGame::query()->findOrFail($gameId);
        $userId = (string) Auth::id();
        $isHost = StopRoom::query()->whereKey($game->room_id)->where('host_id', $userId)->exists();

        abort_unless($isHost || StopPlayer::query()->where(['game_id' => $game->id, 'user_id' => $userId])->exists(), 403);

        return response()->json(['success' => true] + $this->presenter->snapshot($game, $userId, now()));
    }

    public function start(string $gameId) : JsonResponse
    {
        $game = StopGame::query()->findOrFail($gameId);
        $room = StopRoom::query()->findOrFail($game->room_id);
        abort_unless((string) $room->host_id === (string) Auth::id(), 403, 'Solo el anfitrión puede empezar la partida.');

        try {
            $round = $this->runner->start($game);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->httpStatus());
        }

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
        ]);

        $room = StopRoom::create([
            'code' => $this->newCode(),
            'title' => $data['title'],
            'host_id' => Auth::id(),
            'locale' => $data['locale'] ?? config('stop.default_locale'),
            'visibility' => $data['visibility'] ?? 'public',
            'max_players' => $data['max_players'] ?? 20,
            'rounds_count' => $data['rounds_count'] ?? $cfg['rounds']['default'],
            'categories_per_round' => $data['categories_per_round'] ?? $cfg['categories_per_round']['default'],
            'round_seconds' => $data['round_seconds'] ?? $cfg['round_seconds']['default'],
            'grace_seconds' => $cfg['grace_seconds'],
            'hard_letters' => (bool) ($data['hard_letters'] ?? false),
        ]);
        $game = $this->games->createGame($room);
        // El anfitrión entra en la misma petición: una sala nunca queda sin su anfitrión jugando.
        $this->games->join($game, (string) Auth::id());

        return response()->json(['success' => true, 'game_id' => (string) $game->id, 'code' => $room->code], 201);
    }

    /** Código de sala sin caracteres ambiguos (0/O, 1/I); reintenta si ya existe. */
    private function newCode() : string
    {
        for ($i = 0; $i < 10; $i++) {
            $code = '';
            for ($c = 0; $c < 8; $c++) {
                $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
            if (! StopRoom::withTrashed()->where('code', $code)->exists()) {
                return $code;
            }
        }

        throw new RuntimeException('No se pudo generar un código de sala único.');
    }
}
