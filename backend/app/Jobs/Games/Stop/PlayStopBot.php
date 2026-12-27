<?php

declare(strict_types=1);

namespace App\Jobs\Games\Stop;

use App\Domains\Games\Stop\Exceptions\StopException;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Models\StopWord;
use App\Domains\Games\Stop\Services\StopBots;
use App\Domains\Games\Stop\Services\StopGameRunner;
use App\Domains\Games\Stop\Services\StopRoundService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Un bot del modo práctica responde su ronda: por cada categoría elige al azar una palabra aprobada del diccionario
 * con la letra de la ronda (según el nivel, a veces «no la sabe» y la deja vacía) y, si el nivel lo decide y rellenó
 * todas las casillas, pulsa ¡STOP!. Pasa por las mismas reglas que un jugador (plazos, validaciones).
 */
class PlayStopBot implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 20;
    public int $tries = 1;

    public function __construct(public readonly string $roundId, public readonly string $botUserId)
    {
        if ($queue = config('stop.queue')) {
            $this->onQueue($queue);
        }
    }

    public function handle(StopRoundService $rounds, StopGameRunner $runner, StopBots $bots) : void
    {
        $round = StopRound::query()->find($this->roundId);
        if (! $round || $round->status !== 'open') {
            return;
        }
        $room = StopRoom::query()->whereIn('id', StopGame::query()->where('id', $round->game_id)->select('room_id'))->first();
        if (! $room || ! $room->is_practice) {
            return;
        }

        $level = $bots->level($room->bot_level);
        $filled = 0;
        foreach ($round->category_ids as $categoryId) {
            if (random_int(1, 1000) > $level['know'] * 1000) {
                continue;
            }
            $word = StopWord::query()->where(['category_id' => $categoryId, 'locale' => $room->locale, 'status' => 'approved'])
                ->where('letter', mb_strtoupper((string) $round->letter, 'UTF-8'))->inRandomOrder()->value('word');
            if ($word === null) {
                continue;
            }

            try {
                $rounds->saveAnswer($this->roundId, $this->botUserId, (string) $categoryId, (string) $word);
                $filled++;
            } catch (StopException) {
                return; // la ronda ya no admite respuestas
            }
        }

        if ($filled === count($round->category_ids) && random_int(1, 1000) <= $level['stop'] * 1000) {
            try {
                $runner->pressStop($this->roundId, $this->botUserId);
            } catch (StopException) {
                // Alguien pulsó antes o aún no se puede: no pasa nada.
            }
        }
    }
}
