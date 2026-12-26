<?php

declare(strict_types=1);

namespace App\Domains\Games\Bingo\Events\Concerns;

/**
 * Los avisos "de apoyo" de Bingo (bote y jugadores de la sala, lobby, reloj, ventas, reacciones) salen por una cola propia
 * con un solo worker (FIFO) en vez de la cola general o de la propia petición. Antes una ráfaga de compras competía con
 * el resto de jobs de `default`, y las reacciones y ventas esperaban a Reverb dentro de la petición HTTP.
 *
 * NO se usa en los avisos del sorteo (ficha cantada, ganador, fin): esos se emiten en el acto desde el worker del sorteo
 * (`broadcastReliably`) porque el orden y la entrega importan más que liberar al worker.
 *
 * `BINGO_BROADCAST_QUEUED=false` los vuelve síncronos sin tocar código (Laravel consulta `shouldBroadcastNow`).
 */
trait BroadcastsOnBingoQueue
{
    /** @var list<int> */
    public array $backoff = [1, 3];

    public int $timeout = 15;

    public int $tries = 3;

    public function broadcastQueue() : string
    {
        return (string) config('bingo.broadcast.queue', 'bingo-events');
    }

    public function shouldBroadcastNow() : bool
    {
        return ! config('bingo.broadcast.queued', true);
    }
}
