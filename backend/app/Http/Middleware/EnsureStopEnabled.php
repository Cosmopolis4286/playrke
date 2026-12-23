<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Stop está apagado por defecto: mientras no se active, sus rutas no existen (404). */
class EnsureStopEnabled
{
    public function handle(Request $request, Closure $next) : Response
    {
        abort_unless(config('stop.enabled'), 404);

        return $next($request);
    }
}
