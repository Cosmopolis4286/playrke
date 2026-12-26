<?php

declare(strict_types=1);

namespace App\Events\Games\Stop\Concerns;

/**
 * Los avisos en vivo de Stop salen por una cola propia con un solo worker (FIFO: llegan en el orden en que se generaron)
 * en vez de dentro de la petición o el job que los origina. Antes ¡STOP!, entrar o salir esperaban a Reverb (hasta 5 s si
 * iba lento) y un fallo perdía el aviso; ahora no esperan y un fallo se reintenta (3 intentos).
 *
 * `STOP_BROADCAST_QUEUED=false` los vuelve síncronos sin tocar código (Laravel consulta `shouldBroadcastNow`).
 */
trait BroadcastsOnStopQueue
{
    /** @var list<int> */
    public array $backoff = [1, 3];

    public int $timeout = 15;

    public int $tries = 3;

    public function broadcastQueue() : string
    {
        return (string) config('stop.broadcast.queue', 'stop-events');
    }

    public function shouldBroadcastNow() : bool
    {
        return ! config('stop.broadcast.queued', true);
    }
}
