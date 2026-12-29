<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Stop;

use App\Domains\Games\Stop\Services\StopCategoryCatalog;
use App\Domains\Games\Stop\Services\StopHostingRules;
use App\Domains\Games\Stop\Services\StopInvitationService;
use App\Domains\Games\Stop\Services\StopLobby;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/** Páginas de Stop: entrada (crear/unirse por código) y sala de juego. */
final class StopPageController extends Controller
{
    public function index(StopHostingRules $hosting, StopLobby $lobby, StopInvitationService $invitations, StopCategoryCatalog $catalog) : Response
    {
        $open = $lobby->openRooms(null, (string) Auth::id());

        return Inertia::render('Games/Stop/Index', [
            'uiLocale' => app()->getLocale(),
            // canCreate: puede ver el formulario (jugadores: solo privadas). isStaff: además ve los enlaces de administración.
            'canCreate' => $hosting->canHost(Auth::user()),
            'isStaff' => $hosting->isStaff(Auth::user()),
            'playerRoomMaxPlayers' => (int) config('stop.player_rooms.max_players'),
            'limits' => config('stop.rooms'),
            'locales' => array_values((array) config('stop.locales')),
            // Categorías elegibles al crear la sala, por idioma (las solo en español no salen para una sala en inglés).
            'categoriesByLocale' => collect((array) config('stop.locales'))->mapWithKeys(fn ($l) => [$l => $catalog->forLocale((string) $l)])->all(),
            'rooms' => $open['rooms'],
            'lobbyMeta' => $open['meta'],
            'liveRooms' => $lobby->liveRooms((string) Auth::id()),
            'invitations' => $invitations->pendingFor((string) Auth::id()),
        ]);
    }

    /** La página solo pinta; el estado y los permisos los resuelve el endpoint JSON `stop.games.show`. */
    public function play(string $gameId) : Response
    {
        return Inertia::render('Games/Stop/Play', [
            'uiLocale' => app()->getLocale(),
            'gameId' => $gameId,
            'userId' => (string) Auth::id(),
        ]);
    }
}
