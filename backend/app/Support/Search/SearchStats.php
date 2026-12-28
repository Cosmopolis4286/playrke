<?php

namespace App\Support\Search;

use Illuminate\Support\Facades\Cache;

/** Contadores diarios (solo números) de la vigilancia de búsquedas: lentas, bloqueadas, topadas y filtros descartados. */
final class SearchStats
{
    public const KINDS = ['slow', 'throttled', 'per_page_clamped', 'filters_dropped'];

    public static function hit(string $kind) : void
    {
        try {
            $key = self::key($kind, now()->format('Y-m-d'));
            Cache::add($key, 0, now()->addDays(35));
            Cache::increment($key);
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
        return "search_stats:{$kind}:{$date}";
    }
}
