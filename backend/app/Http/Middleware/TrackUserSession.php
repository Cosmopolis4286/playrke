<?php

namespace App\Http\Middleware;

use App\Services\Security\ActiveSessionsCounter;
use App\Services\Security\SessionRevoker;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Con sesiones en Redis no hay forma de saber de quién es cada sesión: esto la anota en el índice del usuario la primera
 * vez que se ve autenticada (una vez por sesión, no por petición) para poder listarla y cerrarla. No hace nada con el
 * driver database. También da el latido (una vez por minuto) del contador de sesiones activas del dashboard.
 */
class TrackUserSession
{
    public function __construct(private readonly SessionRevoker $sessions, private readonly ActiveSessionsCounter $active)
    {
    }

    public function handle(Request $request, Closure $next) : Response
    {
        $user = $request->user();

        if ($user && config('session.driver') !== 'database' && $request->hasSession() && $request->session()->get('tracked_for') !== (string) $user->id) {
            $this->sessions->track($user->id, $request->session()->getId(), $request->ip(), $request->userAgent());
            $request->session()->put('tracked_for', (string) $user->id);
        }

        // Latido para el contador de sesiones activas: a lo sumo una vez por minuto y sesión (no una escritura por petición).
        if ($user && config('session.driver') !== 'database' && $request->hasSession() && time() - (int) $request->session()->get('active_ping_at', 0) >= 60) {
            $this->active->touch($request->session()->getId());
            $request->session()->put('active_ping_at', time());
        }

        return $next($request);
    }
}
