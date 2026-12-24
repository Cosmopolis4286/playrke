<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Events\Games\Stop\StopLobbyChanged;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Avisa en tiempo real a quienes están en el lobby. Solo salas PÚBLICAS: de una privada no sale nada, ni su id.
 * Si Reverb falla, el aviso se pierde pero la acción (entrar, empezar...) sigue: el lobby se resincroniza por sondeo.
 */
final class StopLobbyBroadcaster
{
    public function __construct(private readonly StopLobby $lobby)
    {
    }

    /** La sala dejó de estar abierta (empezó o se canceló). */
    public function roomClosed(StopGame $game) : void
    {
        $visibility = StopRoom::query()->whereKey($game->room_id)->value('visibility');
        if ($visibility !== 'public') {
            return;
        }

        $this->send(new StopLobbyChanged('remove', (string) $game->id));
    }

    /** Entró un jugador (o se creó la sala con su anfitrión): publica el resumen actualizado. */
    public function roomUpdated(StopGame $game) : void
    {
        $room = StopRoom::query()->find($game->room_id);
        if (! $room || $room->visibility !== 'public') {
            return;
        }

        $players = StopPlayer::query()->where('game_id', $game->id)->count();
        $this->send(new StopLobbyChanged('upsert', (string) $game->id, $this->lobby->summary($room, $game, $players)));
    }

    private function send(StopLobbyChanged $event) : void
    {
        try {
            event($event);
        } catch (Throwable $e) {
            Log::warning('Stop: no se pudo avisar al lobby en tiempo real', ['error' => $e->getMessage()]);
        }
    }
}
