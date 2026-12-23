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

/**
 * Cierra una ronda al vencer su plazo. Se despacha al empezar la ronda
 * (vencimiento del reloj) y de nuevo al pulsarse ¡STOP! (fin del margen de
 * gracia). Idempotente: si la ronda ya cerró, o aún no vence porque ¡STOP!
 * movió el plazo, no hace nada (el otro despacho se encarga).
 */
class CloseStopRound implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 15;
    public int $tries = 1;

    public function __construct(public readonly string $roundId)
    {
        if ($queue = config('stop.queue')) {
            $this->onQueue($queue);
        }
    }

    public function handle(StopGameRunner $runner) : void
    {
        try {
            $runner->closeRound($this->roundId);
        } catch (StopException) {
            // Aún no vence: el despacho del margen de gracia la cerrará.
        } catch (Throwable $e) {
            Log::error('[Stop] Error cerrando la ronda: ' . $e->getMessage(), ['round_id' => $this->roundId]);
        }
    }
}
