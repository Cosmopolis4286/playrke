<?php

declare(strict_types=1);

namespace App\Jobs\Games\Trivia;

use App\Domains\Games\Trivia\Services\TriviaJoinBroadcaster;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Último aviso de una ráfaga de entradas a la sala de espera: publica de una vez a todos los que entraron. */
class PublishTriviaRoomJoins implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 15;

    public int $tries = 2;

    public function __construct(public readonly string $roomId)
    {
        if ($queue = config('trivia.queue')) {
            $this->onQueue($queue);
        }
    }

    public function handle(TriviaJoinBroadcaster $broadcaster) : void
    {
        $broadcaster->publishPending($this->roomId);
    }
}
