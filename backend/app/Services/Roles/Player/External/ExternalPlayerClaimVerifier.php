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

    private const MAX_FAILS_PER_PLAYER = 5;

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

    /** Teléfono visible sin exponerlo completo: "••••1234". */
    public function mask(?string $phone) : ?string
    {
        $suffix = $this->suffix($phone);

        return $suffix === null ? null : '••••' . $suffix;
    }

    /**
     * @return array{result: string, retry_after: int|null}
     */
    public function verify(ExternalPlayer $player, string $input, string $ip) : array
    {
        $playerKey = 'ext-claim:player:' . $player->id;
        $ipKey = 'ext-claim:ip:' . $ip;

        if (RateLimiter::tooManyAttempts($playerKey, self::MAX_FAILS_PER_PLAYER)
            || RateLimiter::tooManyAttempts($ipKey, self::MAX_FAILS_PER_IP)) {
            return [
                'result' => self::RESULT_LOCKED,
                'retry_after' => max(RateLimiter::availableIn($playerKey), RateLimiter::availableIn($ipKey)),
            ];
        }

        $expected = $this->suffix($player->phone);

        if ($expected !== null && hash_equals($expected, preg_replace('/\D/', '', $input) ?? '')) {
            RateLimiter::clear($playerKey);
            session([self::SESSION_KEY . '.' . $player->id => time() + self::VALID_MINUTES * 60]);

            return ['result' => self::RESULT_OK, 'retry_after' => null];
        }

        RateLimiter::hit($playerKey, self::LOCKOUT_SECONDS);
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
