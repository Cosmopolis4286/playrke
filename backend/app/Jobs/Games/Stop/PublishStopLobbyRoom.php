<?php

declare(strict_types=1);

namespace App\Jobs\Games\Stop;

use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Services\StopLobbyBroadcaster;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Último aviso del lobby de una ráfaga de entradas: publica el resumen actual de la sala (con todos los que entraron
 * mientras tanto). Si la sala ya empezó o se canceló no hace nada: el aviso de cierre ya salió.
 */
class PublishStopLobbyRoom implements ShouldQueue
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

    public function handle(StopLobbyBroadcaster $lobby) : void
    {
        $game = StopGame::query()->find($this->gameId);
        if (! $game || $game->status !== StopGameStatus::WAITING->value) {
            return;
        }

        $lobby->publishTrailing($game);
    }
}
