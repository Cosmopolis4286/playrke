<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Models\StopGame;
use App\Events\Games\Stop\StopPlayersChanged;
use App\Jobs\Games\Stop\PublishStopPlayers;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Avisa a la sala de espera de que cambió la lista de jugadores, para que no haga falta consultarla cada pocos
 * segundos. Solo id y nombre (50 jugadores caben de sobra en los 10 KB de Reverb); un fallo del tiempo real nunca
 * rompe entrar o salir: el cliente resincroniza igualmente.
 *
 * Las ráfagas se juntan (misma ventana que el lobby, `stop.lobby.coalesce_seconds`): el primer aviso sale al instante y el
 * resto se resume en un único aviso final con la lista del momento (antes, 50 entradas seguidas eran 50 avisos y 50
 * consultas de clasificación). Si alguna entrada del grupo cambió de anfitrión, el aviso final lo conserva.
 */
final class StopPlayersBroadcaster
{
    public function __construct(private readonly StopStatePresenter $presenter)
    {
    }

    /** `$hostChanged`: la sala pasó a otro anfitrión; los clientes vuelven a pedir su estado (botones y código de la sala). */
    public function changed(StopGame $game, bool $hostChanged = false) : void
    {
        $window = max(0, (int) config('stop.lobby.coalesce_seconds'));

        if ($window > 0 && ! Cache::add($this->sentKey($game), 1, $window)) {
            if ($hostChanged) {
                Cache::put($this->hostKey($game), 1, $window + 5);
            }
            if (Cache::add($this->trailingKey($game), 1, $window + 1)) {
                PublishStopPlayers::dispatch((string) $game->id)->delay(now()->addSeconds($window));
            }

            return;
        }

        $this->publish($game, $hostChanged);
    }

    /** Aviso final de una ráfaga (lo despacha el job): reinicia la ventana para que lo siguiente también se junte. */
    public function publishTrailing(StopGame $game) : void
    {
        Cache::forget($this->trailingKey($game));
        $hostChanged = (bool) Cache::pull($this->hostKey($game));
        $this->publish($game, $hostChanged);

        $window = max(0, (int) config('stop.lobby.coalesce_seconds'));
        if ($window > 0) {
            Cache::put($this->sentKey($game), 1, $window);
        }
    }

    private function hostKey(StopGame $game) : string
    {
        return 'stop:players:host-changed:' . $game->id;
    }

    private function publish(StopGame $game, bool $hostChanged) : void
    {
        try {
            $players = array_map(
                fn (array $s) => ['user_id' => $s['user_id'], 'name' => $s['name']],
                $this->presenter->standings((string) $game->id),
            );
            broadcast(new StopPlayersChanged((string) $game->id, ['players' => $players, 'host_changed' => $hostChanged]));
        } catch (Throwable $e) {
            Log::warning('[Stop] no se pudo avisar del cambio de jugadores: ' . $e->getMessage(), ['game_id' => (string) $game->id]);
        }
    }

    private function sentKey(StopGame $game) : string
    {
        return 'stop:players:sent:' . $game->id;
    }

    private function trailingKey(StopGame $game) : string
    {
        return 'stop:players:trailing:' . $game->id;
    }
}
