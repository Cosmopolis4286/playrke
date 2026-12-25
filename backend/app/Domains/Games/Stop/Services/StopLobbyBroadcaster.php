<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Events\Games\Stop\StopLobbyChanged;
use App\Jobs\Games\Stop\PublishStopLobbyRoom;
use Illuminate\Support\Facades\Cache;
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

    /** Aviso final de una ráfaga (lo despacha el job): reinicia la ventana para que lo siguiente también se junte. */
    public function publishTrailing(StopGame $game) : void
    {
        Cache::forget($this->trailingKey($game));
        $this->publish($game);

        $window = max(0, (int) config('stop.lobby.coalesce_seconds'));
        if ($window > 0) {
            Cache::put($this->sentKey($game), 1, $window);
        }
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

    /**
     * Entró un jugador (o se creó la sala con su anfitrión): publica el resumen actualizado. Ráfagas de entradas se juntan:
     * el primer aviso de la ventana (`stop.lobby.coalesce_seconds`) sale al instante y el resto se resume en un único aviso
     * final, para que 20 entradas seguidas no sean 20 mensajes a todos los que miran el lobby. Con 0 no se junta nada.
     */
    public function roomUpdated(StopGame $game) : void
    {
        $window = max(0, (int) config('stop.lobby.coalesce_seconds'));
        if ($window > 0 && ! Cache::add($this->sentKey($game), 1, $window)) {
            if (Cache::add($this->trailingKey($game), 1, $window + 1)) {
                PublishStopLobbyRoom::dispatch((string) $game->id)->delay(now()->addSeconds($window));
            }

            return;
        }

        $this->publish($game);
    }

    private function publish(StopGame $game) : void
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

    private function sentKey(StopGame $game) : string
    {
        return 'stop:lobby:sent:' . $game->id;
    }

    private function trailingKey(StopGame $game) : string
    {
        return 'stop:lobby:trailing:' . $game->id;
    }
}
