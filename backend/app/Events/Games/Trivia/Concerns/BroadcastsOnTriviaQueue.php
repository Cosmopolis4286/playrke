<?php

declare(strict_types=1);

namespace App\Events\Games\Trivia\Concerns;

/**
 * Los avisos del ciclo de la partida (pregunta enviada o cerrada, inicio, pausa, final…) se publican desde una cola propia
 * con un solo worker (FIFO: llegan en orden) en vez de dentro del job o la petición que los origina.
 *
 * Antes cada uno esperaba a Reverb (hasta 5 s) con el lock de avance tomado, y un fallo se registraba y el aviso se perdía.
 * Ahora el ciclo no espera a Reverb y un fallo se reintenta (3 intentos).
 *
 * `TRIVIA_BROADCAST_QUEUED=false` los vuelve síncronos sin tocar código (Laravel consulta `shouldBroadcastNow`).
 */
trait BroadcastsOnTriviaQueue
{
    /** @var list<int> */
    public array $backoff = [1, 3];

    public int $timeout = 15;

    public int $tries = 3;

    public function broadcastQueue() : string
    {
        return (string) config('trivia.broadcast.queue', 'trivia-events');
    }

    public function shouldBroadcastNow() : bool
    {
        return ! config('trivia.broadcast.queued', true);
    }
}
