<?php

declare(strict_types=1);

namespace App\Jobs\Games\Stop;

use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Services\StopPlayersBroadcaster;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Último aviso de la lista de jugadores de una ráfaga de entradas o salidas: publica la lista actual (con todos los
 * cambios que hubo mientras tanto). Si la partida ya no existe no hace nada.
 */
class PublishStopPlayers implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 15;

    public int $tries = 2;

    public function __construct(public readonly string $gameId)
    {
        if ($queue = config('stop.queue')) {
            $this->onQueue($queue);
        }
    }

    public function handle(StopPlayersBroadcaster $players) : void
    {
        $game = StopGame::query()->find($this->gameId);
        if (! $game) {
            return;
        }

        $players->publishTrailing($game);
    }
}
