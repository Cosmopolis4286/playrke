<?php

declare(strict_types=1);

namespace App\Jobs\Games\Stop;

use App\Domains\Games\Stop\Exceptions\StopException;
use App\Domains\Games\Stop\Services\StopGameRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Pasa a la siguiente ronda (o termina) tras la revisión. Idempotente por ronda. */
class AdvanceStopGame implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 15;
    public int $tries = 1;

    public function __construct(public readonly string $gameId, public readonly int $afterRound)
    {
        if ($queue = config('stop.queue')) {
            $this->onQueue($queue);
        }
    }

    public function handle(StopGameRunner $runner) : void
    {
        try {
            $runner->advance($this->gameId, $this->afterRound);
        } catch (StopException) {
            // La partida ya avanzó o terminó por otro camino.
        } catch (Throwable $e) {
            Log::error('[Stop] Error avanzando la partida: ' . $e->getMessage(), ['game_id' => $this->gameId]);
        }
    }
}
