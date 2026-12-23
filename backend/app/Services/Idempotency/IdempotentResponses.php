<?php

declare(strict_types=1);

namespace App\Services\Idempotency;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Hace seguro reintentar una petición que cobra dinero (por ejemplo, la compra de cartones tras un corte de red:
 * el primer intento pudo completarse y el jugador nunca vio la respuesta).
 *
 * El cliente manda una cabecera `Idempotency-Key` (un UUID por intento). Con la misma clave y el mismo contenido:
 *  - si el primer intento terminó bien, se devuelve su respuesta tal cual (`Idempotent-Replay: true`) sin repetir nada;
 *  - si todavía está en curso, 409 (no se ejecuta dos veces a la vez);
 *  - si la clave se reutiliza con otro contenido, 422.
 * Solo se guardan respuestas exitosas: un fallo no queda "pegado" y se puede reintentar. Sin cabecera todo
 * funciona como antes.
 */
final class IdempotentResponses
{
    private const LOCK_SECONDS = 60;
    private const TTL_SECONDS = 600;

    /**
     * @param string                   $scope qué operación es (p. ej. "bingo-buy:{sala}"); la clave se separa por usuario y operación
     * @param callable(): JsonResponse $run
     */
    public function handle(Request $request, string $scope, callable $run) : JsonResponse
    {
        $key = $request->header('Idempotency-Key');

        if ($key === null || $key === '') {
            return $run();
        }

        if (! preg_match('/^[A-Za-z0-9_\-]{8,64}$/', $key)) {
            return response()->json(['success' => false, 'message' => 'La clave de idempotencia no es válida.'], 422);
        }

        $base = 'idempotency:' . $scope . ':' . ($request->user()?->getAuthIdentifier() ?? 'guest') . ':' . $key;
        $fingerprint = sha1(json_encode($this->sorted($request->all())));

        if (($replay = $this->replay($base, $fingerprint)) !== null) {
            return $replay;
        }

        $lock = Cache::lock($base . ':lock', self::LOCK_SECONDS);

        if (! $lock->get()) {
            return response()->json(['success' => false, 'message' => 'Esta operación ya se está procesando. Espera unos segundos.'], 409);
        }

        try {
            // Otro intento pudo terminar justo antes de que tomáramos el candado.
            if (($replay = $this->replay($base, $fingerprint)) !== null) {
                return $replay;
            }

            $response = $run();

            if ($response->isSuccessful()) {
                Cache::put($base . ':result', [
                    'fingerprint' => $fingerprint,
                    'status' => $response->getStatusCode(),
                    'body' => $response->getData(true),
                ], self::TTL_SECONDS);
            }

            return $response;
        } finally {
            $lock->release();
        }
    }

    private function replay(string $base, string $fingerprint) : ?JsonResponse
    {
        $stored = Cache::get($base . ':result');

        if (! is_array($stored)) {
            return null;
        }

        if ($stored['fingerprint'] !== $fingerprint) {
            return response()->json(['success' => false, 'message' => 'Esa clave de idempotencia ya se usó con otra solicitud.'], 422);
        }

        return response()->json($stored['body'], $stored['status'], ['Idempotent-Replay' => 'true']);
    }

    private function sorted(mixed $value) : mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(fn ($v) => $this->sorted($v), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
