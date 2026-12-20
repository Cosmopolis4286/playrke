<?php

namespace App\Services\Roles\Player\External;

use App\Models\Roles\Player\External\ExternalPlayer;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Segundo factor liviano para que un ExternalPlayer pueda RECLAMAR bingo.
 *
 * El `link` público es la única credencial de un jugador externo; si se
 * reenvía o se filtra, cualquiera podría cantar bingo por él. Antes de
 * reclamar se exige confirmar los últimos 4 dígitos del teléfono con el que
 * el vendedor lo registró. La verificación queda en la sesión del navegador
 * (no en el enlace), vence a las 6 h y los intentos fallidos se bloquean
 * por jugador y por IP.
 *
 * No sustituye a un OTP por mensajería (requiere proveedor externo); sube
 * el costo de abusar de un enlace filtrado sin añadir fricción al flujo.
 */
final class ExternalPlayerClaimVerifier
{
    public const RESULT_INVALID = 'invalid';

    public const RESULT_LOCKED = 'locked';
    public const RESULT_OK = 'ok';

    private const LOCKOUT_SECONDS = 900;

    private const MAX_FAILS_PER_IP = 15;

    /** Techo global por jugador (suma de todas las IPs): frena adivinar con muchas IPs. */
    private const MAX_FAILS_PER_PLAYER = 50;

    /** Fallos por jugador DESDE una misma IP: bloquea al que adivina, no al dueño. */
    private const MAX_FAILS_PER_PLAYER_AND_IP = 5;

    private const PLAYER_WINDOW_SECONDS = 3600;

    private const SESSION_KEY = 'external_claim_verified';

    private const VALID_MINUTES = 360;

    /** Sin teléfono utilizable no hay con qué verificar: no se exige el paso. */
    public function isRequiredFor(ExternalPlayer $player) : bool
    {
        return $this->suffix($player->phone) !== null;
    }

    public function isVerified(ExternalPlayer $player) : bool
    {
        if (! $this->isRequiredFor($player)) {
            return true;
        }

        $expiresAt = session(self::SESSION_KEY . '.' . $player->id);

        return is_int($expiresAt) && $expiresAt > time();
    }

    /**
     * Teléfono visible sin exponerlo: solo el inicio ("+584••••••••"), NUNCA
     * los últimos 4 dígitos, que son justo lo que se pide como segundo
     * factor. Mostrarlos regalaba la respuesta a quien tuviera el enlace.
     */
    public function mask(?string $phone) : ?string
    {
        if ($this->suffix($phone) === null) {
            return null;
        }

        $phone = trim((string) $phone);
        $digits = preg_replace('/\D/', '', $phone) ?? '';
        $visible = max(0, min(3, strlen($digits) - 5));

        return (str_starts_with($phone, '+') ? '+' : '')
            . substr($digits, 0, $visible)
            . str_repeat('•', strlen($digits) - $visible);
    }

    /**
     * @return array{result: string, retry_after: int|null}
     */
    public function verify(ExternalPlayer $player, string $input, string $ip) : array
    {
        $pairKey = 'ext-claim:pair:' . $player->id . ':' . $ip;
        $playerKey = 'ext-claim:player:' . $player->id;
        $ipKey = 'ext-claim:ip:' . $ip;

        // El bloqueo principal es por (jugador, IP): quien tenga el enlace y
        // falle no puede dejar fuera al dueño desde otra red. El techo global
        // por jugador solo corta ataques distribuidos.
        $limits = [
            [$pairKey, self::MAX_FAILS_PER_PLAYER_AND_IP],
            [$playerKey, self::MAX_FAILS_PER_PLAYER],
            [$ipKey, self::MAX_FAILS_PER_IP],
        ];

        $locked = array_filter($limits, fn (array $l) => RateLimiter::tooManyAttempts($l[0], $l[1]));

        if ($locked !== []) {
            return [
                'result' => self::RESULT_LOCKED,
                'retry_after' => max(array_map(fn (array $l) => RateLimiter::availableIn($l[0]), $locked)),
            ];
        }

        $expected = $this->suffix($player->phone);

        if ($expected !== null && hash_equals($expected, preg_replace('/\D/', '', $input) ?? '')) {
            RateLimiter::clear($pairKey);
            session([self::SESSION_KEY . '.' . $player->id => time() + self::VALID_MINUTES * 60]);

            return ['result' => self::RESULT_OK, 'retry_after' => null];
        }

        RateLimiter::hit($pairKey, self::LOCKOUT_SECONDS);
        RateLimiter::hit($playerKey, self::PLAYER_WINDOW_SECONDS);
        RateLimiter::hit($ipKey, self::LOCKOUT_SECONDS);

        Log::warning('[ExternalPlayerClaimVerifier] Verificación de reclamo fallida.', [
            'external_player_id' => (string) $player->id,
            'ip' => $ip,
        ]);

        return ['result' => self::RESULT_INVALID, 'retry_after' => null];
    }

    private function suffix(?string $phone) : ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone) ?? '';

        return strlen($digits) >= 4 ? substr($digits, -4) : null;
    }
}
