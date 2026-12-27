<?php

namespace App\Services\Security;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Sesiones con actividad reciente (tarjeta "sesiones activas" del dashboard del superadmin).
 *  - driver database: cuenta filas de la tabla sessions por last_activity.
 *  - redis (producción): Redis guarda cada sesión por id sin fecha consultable, así que TrackUserSession avisa con touch()
 *    como máximo una vez por minuto y por sesión, y aquí se cuenta con un conjunto ordenado (id → último aviso).
 *    Con un cache que no sea Redis (tests) se guarda un mapa equivalente en caché.
 */
final class ActiveSessionsCounter
{
    private const KEY = 'active-sessions';

    public function count(int $minutes = 15) : int
    {
        $since = now()->getTimestamp() - $minutes * 60;

        if (config('session.driver') === 'database') {
            return (int) DB::table(config('session.table', 'sessions'))->where('last_activity', '>', $since)->count();
        }

        try {
            if ($this->usesRedis()) {
                $conn = $this->connection();
                $conn->zremrangebyscore(self::KEY, '-inf', (string) ($since - 3600)); // limpieza: lo de hace más de 1 h + ventana
                $count = $conn->zcount(self::KEY, (string) ($since + 1), '+inf');

                return (int) $count;
            }

            return count(array_filter((array) Cache::get(self::KEY, []), fn ($at) => $at > $since));
        } catch (Throwable) {
            return 0; // el contador es informativo: nunca debe romper el dashboard
        }
    }

    /** Marca la sesión como activa ahora. No hace nada con el driver database (ya tiene last_activity). */
    public function touch(string $sessionId) : void
    {
        if (config('session.driver') === 'database') {
            return;
        }

        try {
            if ($this->usesRedis()) {
                $this->connection()->zadd(self::KEY, now()->getTimestamp(), $sessionId);

                return;
            }

            $map = array_filter((array) Cache::get(self::KEY, []), fn ($at) => $at > now()->getTimestamp() - 3600);
            $map[$sessionId] = now()->getTimestamp();
            Cache::put(self::KEY, $map, 3600);
        } catch (Throwable) {
            // best-effort
        }
    }

    private function connection()
    {
        return Redis::connection(config('cache.stores.redis.connection', 'cache'));
    }

    private function usesRedis() : bool
    {
        return config('cache.default') === 'redis';
    }
}
