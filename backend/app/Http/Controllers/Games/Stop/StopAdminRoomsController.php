<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Stop;

use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Services\StopDisplayName;
use App\Domains\Games\Stop\Services\StopRoomModeration;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Salas de Stop abiertas (en espera o en juego) para que un admin las modere: cerrar una sala o expulsar a un jugador.
 * Muestra el usuario (nunca el nombre real) y no el código de la sala; las de práctica no salen (son de un solo humano).
 */
final class StopAdminRoomsController extends Controller
{
    private const LIMIT = 100;

    public function __construct(private readonly StopRoomModeration $moderation)
    {
    }

    public function close(string $gameId) : JsonResponse
    {
        $this->moderation->close(StopGame::query()->findOrFail($gameId), (string) Auth::id());

        return response()->json(['success' => true]);
    }

    public function index() : Response
    {
        $games = StopGame::query()
            ->join('stop_rooms', 'stop_rooms.id', '=', 'stop_games.room_id')
            ->whereIn('stop_games.status', ['waiting', 'playing'])->where('stop_rooms.is_practice', false)
            ->orderByDesc('stop_games.id')->limit(self::LIMIT)
            ->get(['stop_games.id', 'stop_games.room_id', 'stop_games.status', 'stop_games.current_round', 'stop_games.created_at']);

        $rooms = StopRoom::query()->whereIn('id', $games->pluck('room_id'))->get()->keyBy('id');
        $players = StopPlayer::query()->whereIn('game_id', $games->pluck('id'))->get(['game_id', 'user_id', 'left_at'])->groupBy('game_id');
        $names = User::query()->whereIn('id', $players->flatten()->pluck('user_id')->merge($rooms->pluck('host_id'))->unique())->get()
            ->mapWithKeys(fn (User $u) => [(string) $u->id => StopDisplayName::for($u)]);

        return Inertia::render('Games/Stop/Admin/Rooms', [
            'uiLocale' => app()->getLocale(),
            'rooms' => $games->map(fn (StopGame $g) => [
                'game_id' => (string) $g->id,
                'title' => $rooms[$g->room_id]->title,
                'visibility' => $rooms[$g->room_id]->visibility,
                'status' => $g->status,
                'round' => (int) $g->current_round,
                'rounds' => (int) $rooms[$g->room_id]->rounds_count,
                'created_at' => (string) $g->created_at,
                'host_id' => (string) $rooms[$g->room_id]->host_id,
                'host' => $names[(string) $rooms[$g->room_id]->host_id] ?? '—',
                'players' => ($players[$g->id] ?? collect())->map(fn ($p) => [
                    'user_id' => (string) $p->user_id,
                    'name' => $names[(string) $p->user_id] ?? '—',
                    'left' => $p->left_at !== null,
                ])->values()->all(),
            ])->values()->all(),
        ]);
    }

    public function removePlayer(string $gameId, string $userId) : JsonResponse
    {
        $this->moderation->remove(StopGame::query()->findOrFail($gameId), (string) Auth::id(), $userId, asStaff: true);

        return response()->json(['success' => true]);
    }
}
