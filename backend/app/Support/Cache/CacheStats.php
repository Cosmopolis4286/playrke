<?php

namespace App\Support\Cache;

use Illuminate\Support\Facades\Cache;

/** Contadores diarios (solo números) de la salud de la caché. Los aciertos y fallos se muestrean (1 de cada N). */
final class CacheStats
{
    public const KINDS = ['hits', 'misses', 'stale_served', 'external_failures', 'badge_hits'];

    public static function hit(string $kind, int $by = 1) : void
    {
        try {
            $key = self::key($kind, now()->format('Y-m-d'));
            Cache::add($key, 0, now()->addDays(35));
            Cache::increment($key, $by);
        } catch (\Throwable) {
            // las métricas nunca bloquean una petición
        }
    }

    public static function get(string $kind, string $date) : int
    {
        return (int) Cache::get(self::key($kind, $date), 0);
    }

    private static function key(string $kind, string $date) : string
    {
        return "cache_stats:{$kind}:{$date}";
    }
}
