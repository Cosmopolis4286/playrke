<?php

namespace App\Domains\Games\Bingo\Services\Game;

use Illuminate\Support\Facades\Cache;

/**
 * Latido del worker que lleva un sorteo: lo escribe cada ficha y permite a otro proceso saber si el dueño del lock
 * murió (ver isStale). Extraído de BingoDrawService.
 */
final class BingoDrawHeartbeat
{
    /** Margen extra antes de dar por muerto al worker dueño del lock (ver isStale). */
    private const HEARTBEAT_GRACE_SECONDS = 60;

    public static function key(string $roomId) : string
    {
        return "bingo:draw-heartbeat:{$roomId}";
    }

    public static function missingKey(string $roomId) : string
    {
        return "bingo:draw-heartbeat-missing:{$roomId}";
    }

    /** Marca de "sigo sorteando" del worker que tiene el lock (se renueva cada ficha). */
    public function beat(string $roomId) : void
    {
        Cache::put(self::key($roomId), now()->timestamp, now()->addDay());
    }

    /**
     * Sin latido reciente: el worker dueño del lock dejó de sortear. Margen de
     * tres intervalos más 60 s, para no robar el lock a un sorteo vivo que tarde
     * en emitir una ficha.
     *
     * Si el latido no existe pero el lock sigue tomado, no se puede asumir que el dueño vive: la
     * clave se pierde si Redis la desaloja por memoria o se reinicia sin persistencia, y entonces el
     * sorteo quedaba congelado hasta que venciera el lock (mínimo 90 min). Se anota cuándo se vio
     * por primera vez la ausencia y solo se declara vencido si persiste más que ese mismo margen
     * (un dueño vivo la reescribe en cada ficha; así tampoco se roba el lock en el instante entre
     * tomarlo y el primer latido, ni a un lock de una versión anterior que aún no latía).
     */
    public function isStale(string $roomId, int $interval) : bool
    {
        $margin = max($interval, 1) * 3 + self::HEARTBEAT_GRACE_SECONDS;
        $last = Cache::get(self::key($roomId));

        if ($last === null) {
            $missingKey = self::missingKey($roomId);
            $since = Cache::get($missingKey);

            if ($since === null) {
                Cache::put($missingKey, now()->timestamp, now()->addDay());

                return false;
            }

            return now()->timestamp - (int) $since > $margin;
        }

        Cache::forget(self::missingKey($roomId));

        return now()->timestamp - (int) $last > $margin;
    }
}
