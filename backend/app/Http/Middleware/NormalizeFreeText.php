<?php

namespace App\Http\Middleware;

use App\Support\SafeText;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Quita caracteres de control e invisibles/de dirección de texto de todo el
 * texto que llega (cuerpo y query), antes de validar y guardar. Es el punto
 * único para nombres, títulos, notas y razones; no hay que acordarse en cada
 * formulario. Las contraseñas y tokens no se tocan.
 *
 * Cada petición que tuvo que limpiarse suma a un contador diario (solo conteo,
 * sin guardar el valor) que muestra Negocio › Texto libre.
 */
class NormalizeFreeText
{
    public const COUNTER_PREFIX = 'text_safety:normalized:';

    private const SKIP_KEYS = ['password', 'password_confirmation', 'current_password', 'new_password', 'pin', 'token', '_token', 'secret'];

    public function handle(Request $request, Closure $next) : Response
    {
        $changed = false;

        $bags = [$request->query];
        $bags[] = $request->isJson() ? $request->json() : $request->request;

        foreach ($bags as $bag) {
            if (! $bag instanceof ParameterBag || $bag->count() === 0) {
                continue;
            }

            $clean = $this->walk($bag->all(), $changed, 0);
            if ($changed) {
                $bag->replace($clean);
            }
        }

        if ($changed) {
            $this->count();
        }

        return $next($request);
    }

    private function count() : void
    {
        try {
            $key = self::COUNTER_PREFIX . now()->format('Y-m-d');
            Cache::add($key, 0, now()->addDays(35));
            Cache::increment($key);
        } catch (Throwable) {
            // Las métricas nunca bloquean una petición.
        }
    }

    /**
     * @param array<int|string, mixed> $values
     *
     * @return array<int|string, mixed>
     */
    private function walk(array $values, bool &$changed, int $depth) : array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && in_array($key, self::SKIP_KEYS, true)) {
                continue;
            }

            if (is_string($value)) {
                $clean = SafeText::clean($value);
                if ($clean !== $value) {
                    $values[$key] = $clean;
                    $changed = true;
                }
            } elseif (is_array($value) && $depth < 8) {
                $values[$key] = $this->walk($value, $changed, $depth + 1);
            }
        }

        return $values;
    }
}
