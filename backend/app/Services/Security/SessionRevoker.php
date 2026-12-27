<?php

namespace App\Services\Security;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Lista y cierra las sesiones de un usuario. Funciona con los dos drivers que usa el proyecto:
 *  - database (local): tabla `sessions`, que ya tiene user_id.
 *  - redis (producción): Redis guarda la sesión por id y no sabe de quién es, así que se lleva un ÍNDICE por usuario
 *    (`user-sessions:{id}` → id => ip, user agent, momento) que rellena TrackUserSession en cada sesión autenticada.
 *
 * Se usa cuando cambia una credencial (contraseña, restablecimiento, 2FA): quien tuviera una sesión robada o abierta en
 * otro equipo debe volver a autenticarse.
 */
final class SessionRevoker
{
    private const MAX_LISTED = 10;

    /**
     * Cierra todas las sesiones del usuario, salvo $exceptSessionId (la actual, si es quien cambia la credencial).
     *
     * @return int sesiones cerradas
     */
    public function revoke(int|string $userId, ?string $exceptSessionId = null) : int
    {
        if ($this->usesDatabase()) {
            return DB::table(config('session.table', 'sessions'))
                ->where('user_id', $userId)
                ->when($exceptSessionId !== null, fn ($q) => $q->where('id', '!=', $exceptSessionId))
                ->delete();
        }

        $index = $this->index($userId);
        $closed = 0;
        foreach (array_keys($index) as $id) {
            if ($id === $exceptSessionId) {
                continue;
            }
            $this->destroy((string) $id);
            unset($index[$id]);
            $closed++;
        }
        $this->saveIndex($userId, $index);

        return $closed;
    }

    /**
     * Cierra una sesión concreta del usuario.
     */
    public function revokeOne(int|string $userId, string $sessionId) : bool
    {
        if ($this->usesDatabase()) {
            return DB::table(config('session.table', 'sessions'))->where('id', $sessionId)->where('user_id', $userId)->delete() > 0;
        }

        $index = $this->index($userId);
        if (! isset($index[$sessionId])) {
            return false;
        }

        $this->destroy($sessionId);
        unset($index[$sessionId]);
        $this->saveIndex($userId, $index);

        return true;
    }

    /**
     * Sesiones abiertas del usuario (las más recientes primero), con la forma de las filas de la tabla `sessions`.
     *
     * @return list<object{id: string, ip_address: ?string, user_agent: ?string, last_activity: int}>
     */
    public function sessionsFor(int|string $userId) : array
    {
        if ($this->usesDatabase()) {
            return DB::table(config('session.table', 'sessions'))
                ->where('user_id', $userId)
                ->orderByDesc('last_activity')
                ->limit(self::MAX_LISTED)
                ->get(['id', 'ip_address', 'user_agent', 'last_activity'])
                ->all();
        }

        $index = $this->index($userId);
        $alive = [];
        foreach ($index as $id => $info) {
            // La sesión ya pudo caducar en Redis: se quita del índice en vez de mostrarla.
            if ($this->exists((string) $id)) {
                $alive[$id] = $info;
            }
        }
        if (count($alive) !== count($index)) {
            $this->saveIndex($userId, $alive);
        }

        uasort($alive, fn ($a, $b) => ($b['at'] ?? 0) <=> ($a['at'] ?? 0));

        return collect($alive)->take(self::MAX_LISTED)->map(fn ($info, $id) => (object) [
            'id' => (string) $id,
            'ip_address' => $info['ip'] ?? null,
            'user_agent' => $info['ua'] ?? null,
            'last_activity' => (int) ($info['at'] ?? 0),
        ])->values()->all();
    }

    /**
     * Anota la sesión en el índice del usuario (no hace nada con el driver database: ya tiene user_id).
     */
    public function track(int|string $userId, string $sessionId, ?string $ip, ?string $userAgent) : void
    {
        if ($this->usesDatabase()) {
            return;
        }

        $index = $this->index($userId);
        $index[$sessionId] = ['ip' => $ip, 'ua' => $userAgent !== null ? mb_substr($userAgent, 0, 255) : null, 'at' => time()];
        // Tope por usuario: nadie tiene decenas de sesiones vivas; evita que el índice crezca sin límite.
        if (count($index) > 25) {
            uasort($index, fn ($a, $b) => ($b['at'] ?? 0) <=> ($a['at'] ?? 0));
            $index = array_slice($index, 0, 25, true);
        }
        $this->saveIndex($userId, $index);
    }

    private function destroy(string $sessionId) : void
    {
        app('session')->driver()->getHandler()->destroy($sessionId);
    }

    private function exists(string $sessionId) : bool
    {
        return app('session')->driver()->getHandler()->read($sessionId) !== '';
    }

    private function index(int|string $userId) : array
    {
        return (array) Cache::get($this->key($userId), []);
    }

    private function key(int|string $userId) : string
    {
        return 'user-sessions:' . $userId;
    }

    private function saveIndex(int|string $userId, array $index) : void
    {
        if ($index === []) {
            Cache::forget($this->key($userId));

            return;
        }

        Cache::put($this->key($userId), $index, now()->addMinutes((int) config('session.lifetime', 120)));
    }

    private function usesDatabase() : bool
    {
        return config('session.driver') === 'database';
    }
}
