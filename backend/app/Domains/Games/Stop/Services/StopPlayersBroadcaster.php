<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Models\StopGame;
use App\Events\Games\Stop\StopPlayersChanged;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Avisa a la sala de espera de que cambió la lista de jugadores, para que no haga falta consultarla cada pocos
 * segundos. Solo id y nombre (50 jugadores caben de sobra en los 10 KB de Reverb); un fallo del tiempo real nunca
 * rompe entrar o salir: el cliente resincroniza igualmente.
 */
final class StopPlayersBroadcaster
{
    public function __construct(private readonly StopStatePresenter $presenter)
    {
    }

    /** `$hostChanged`: la sala pasó a otro anfitrión; los clientes vuelven a pedir su estado (botones y código de la sala). */
    public function changed(StopGame $game, bool $hostChanged = false) : void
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
}
