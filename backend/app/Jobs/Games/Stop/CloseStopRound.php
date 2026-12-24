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
    /** Reintentos ante fallos transitorios (deadlock, conexión): el cierre y el avance son idempotentes. */
    public int $tries = 3;

    public function __construct(public readonly string $roundId)
    {
        if ($queue = config('stop.queue')) {
            $this->onQueue($queue);
        }
    }

    /** @return list<int> segundos de espera entre reintentos */
    public function backoff() : array
    {
        return [1, 3];
    }

    /** Agotados los reintentos: queda registrado y `stop:sweep` retoma la partida en el siguiente barrido. */
    public function failed(Throwable $e) : void
    {
        Log::critical('[Stop] Error cerrando la ronda tras los reintentos: ' . $e->getMessage(), ['round_id' => $this->roundId]);
    }

    public function handle(StopGameRunner $runner) : void
    {
        try {
            $runner->closeRound($this->roundId);
        } catch (StopException) {
            // Aún no vence: el despacho del margen de gracia la cerrará.
        }
    }
}
