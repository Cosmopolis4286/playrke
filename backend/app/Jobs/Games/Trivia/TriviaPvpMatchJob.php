<?php

declare(strict_types=1);

namespace App\Jobs\Games\Trivia;

use App\Domains\Games\Trivia\Services\TriviaPvpMatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Intenta armar mesas de Trivia PvP de un bucket (moneda, entrada, tamaño). Se lanza al ponerse alguien a buscar y se
 * repite con retraso mientras espera (la ventana de rating se amplía con la espera); el sweep por minuto es la red de seguridad.
 */
final class TriviaPvpMatchJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;
    public int $timeout = 120;

    public int $tries = 1;

    public function __construct(
        public readonly string $currencyId,
        public readonly string $entryFee,
        public readonly int $size,
        public readonly ?string $challengeCode = null,
    ) {
        $this->onQueue((string) (config('trivia.pvp.queue') ?: 'default'));
    }

    public function handle(TriviaPvpMatcher $matcher) : void
    {
        if ($this->challengeCode !== null) {
            $matcher->matchChallenge($this->challengeCode);

            return;
        }

        $matcher->matchBucket($this->currencyId, (float) $this->entryFee, $this->size);
    }
}
