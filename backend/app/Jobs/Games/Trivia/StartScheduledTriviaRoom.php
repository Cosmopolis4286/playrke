<?php

declare(strict_types=1);

namespace App\Jobs\Games\Trivia;

use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Services\ScheduledRoomStarter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Arranca una sala programada a su hora exacta (se encola con delay al programarla o cambiarle la hora). El cron
 * trivia:start-scheduled-rooms sigue como respaldo: recoge lo que este job no hizo (cola caída, jugadores que llegan
 * después del mínimo). Si la sala ya no espera, o cambió de hora, no hace nada.
 */
class StartScheduledTriviaRoom implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 60;

    public int $tries = 1;

    public function __construct(public readonly string $roomId, public readonly int $scheduledAtTimestamp)
    {
        if ($queue = config('trivia.queue')) {
            $this->onQueue($queue);
        }
    }

    public function handle(ScheduledRoomStarter $starter) : void
    {
        $room = TriviaRoom::query()->find($this->roomId);

        if (! $room || $room->status !== 'waiting' || $room->scheduled_at === null
            || $room->scheduled_at->getTimestamp() !== $this->scheduledAtTimestamp || $room->scheduled_at->isFuture()) {
            return;
        }

        try {
            $starter->start($room);
        } catch (Throwable $e) {
            // El cron de respaldo lo reintenta en el minuto siguiente.
            Log::error('[Trivia:Scheduled] El job de inicio exacto falló', ['room_id' => $this->roomId, 'error' => $e->getMessage()]);
        }
    }
}
