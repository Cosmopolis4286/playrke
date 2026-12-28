<?php

namespace App\Http\Middleware;

use App\Support\Search\SearchStats;
use App\Support\Search\SearchTerm;
use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Protege los listados y búsquedas en un solo punto: descarta filtros que llegan como arreglo (?status[a]=b rompía
 * strtoupper() con un 500), topa per_page, acota el texto de búsqueda y limita la frecuencia de búsquedas y listados
 * por persona. Cada acción suma a un contador diario (solo el número).
 */
class LimitListQueries
{
    private const SCALAR_KEYS = ['search', 'q', 'term', 'status', 'type', 'sort', 'direction', 'per_page', 'page', 'date_from', 'date_to'];

    public function handle(Request $request, Closure $next) : Response
    {
        if (! $request->isMethod('GET')) {
            return $next($request);
        }

        $query = $request->query;

        foreach (self::SCALAR_KEYS as $key) {
            if (is_array($query->all()[$key] ?? null)) {
                $query->remove($key);
                SearchStats::hit('filters_dropped');
            }
        }

        if ($query->has('per_page')) {
            $max = (int) config('search.max_per_page', 100);
            $perPage = (int) $query->get('per_page');
            // Solo se topa por arriba; los valores inválidos (0, texto) los rechaza la validación de cada endpoint.
            if ($perPage > $max) {
                $query->set('per_page', $max);
                SearchStats::hit('per_page_clamped');
            }
        }

        $searching = false;
        foreach (['search', 'q', 'term'] as $key) {
            $value = $query->get($key);
            if (is_string($value) && $value !== '') {
                $clean = SearchTerm::clean($value, 0);
                $clean === null || $clean === '' ? $query->remove($key) : $query->set($key, $clean);
                $searching = true;
            }
        }

        if ($searching || str_ends_with($request->path(), 'fetch-list')) {
            $this->throttle($request);
        }

        return $next($request);
    }

    private function throttle(Request $request) : void
    {
        $key = 'search:' . ($request->user()?->id ?? $request->ip());
        $max = (int) config('search.per_minute', 120);

        if (RateLimiter::tooManyAttempts($key, $max)) {
            SearchStats::hit('throttled');
            $wait = RateLimiter::availableIn($key);

            throw new ThrottleRequestsException("Demasiadas búsquedas. Espera {$wait} s.", null, ['Retry-After' => $wait]);
        }

        RateLimiter::hit($key, 60);
    }
}
