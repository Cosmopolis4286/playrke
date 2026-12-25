<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Cache;

/** Caché de vida corta para datos que muchos piden a la vez. Con 0 segundos no cachea (la usan las pruebas y quien lo necesite). */
final class ShortCache
{
    /**
     * @template T
     *
     * @param Closure(): T $callback
     *
     * @return T
     */
    public static function remember(string $key, int $seconds, Closure $callback) : mixed
    {
        return $seconds > 0 ? Cache::remember($key, $seconds, $callback) : $callback();
    }
}
