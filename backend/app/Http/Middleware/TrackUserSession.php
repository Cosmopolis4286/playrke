<?php

namespace App\Http\Middleware;

use App\Services\Security\SessionRevoker;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Con sesiones en Redis no hay forma de saber de quién es cada sesión: esto la anota en el índice del usuario la primera
 * vez que se ve autenticada (una vez por sesión, no por petición) para poder listarla y cerrarla. No hace nada con el
 * driver database.
 */
class TrackUserSession
{
    public function __construct(private readonly SessionRevoker $sessions)
    {
    }

    public function handle(Request $request, Closure $next) : Response
    {
        $user = $request->user();

        if ($user && config('session.driver') !== 'database' && $request->hasSession() && $request->session()->get('tracked_for') !== (string) $user->id) {
            $this->sessions->track($user->id, $request->session()->getId(), $request->ip(), $request->userAgent());
            $request->session()->put('tracked_for', (string) $user->id);
        }

        return $next($request);
    }
}
