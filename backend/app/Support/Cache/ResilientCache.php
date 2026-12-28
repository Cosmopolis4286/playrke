<?php

namespace App\Support\Cache;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Caché para datos que vienen de un servicio externo lento o caído (tasas de cambio):
 *  - un solo proceso recalcula (candado); el resto sirve el último valor bueno en vez de esperar el timeout;
 *  - si la fuente falla, el fallo se recuerda unos segundos (no se reintenta en cada petición);
 *  - el último valor bueno se conserva horas como reserva.
 * El callback devuelve null cuando falla.
 */
final class ResilientCache
{
    /**
     * @template T
     *
     * @param Closure(): ?T $callback
     *
     * @return T|null
     */
    public static function remember(string $key, int $ttl, Closure $callback) : mixed
    {
        $fresh = Cache::get($key);
        if ($fresh !== null) {
            return $fresh;
        }

        $stale = Cache::get("{$key}:stale");

        if (Cache::has("{$key}:failed")) {
            CacheStats::hit('stale_served');

            return $stale;
        }

        $lock = Cache::lock("{$key}:lock", 15);
        if (! $lock->get()) {
            // Otro proceso ya está consultando la fuente: no se espera su timeout.
            CacheStats::hit('stale_served');

            return $stale;
        }

        try {
            // Otro proceso pudo terminar justo antes de que tomáramos el candado.
            $fresh = Cache::get($key);
            if ($fresh !== null) {
                return $fresh;
            }

            $value = $callback();

            if ($value !== null) {
                Cache::put($key, $value, $ttl);
                Cache::put("{$key}:stale", $value, max($ttl, (int) config('performance.external_stale_seconds', 21600)));

                return $value;
            }

            Cache::put("{$key}:failed", 1, max(1, (int) config('performance.external_fail_backoff_seconds', 30)));
            CacheStats::hit('external_failures');
            if ($stale !== null) {
                CacheStats::hit('stale_served');
            }

            return $stale;
        } finally {
            $lock->release();
        }
    }
}
