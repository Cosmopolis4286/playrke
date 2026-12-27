<?php

namespace App\Services\Security;

use App\Models\User;
use App\Models\UserSecurityEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Verificación en dos pasos con TOTP (RFC 6238: HMAC-SHA1, 30 s, 6 dígitos), compatible con Google Authenticator,
 * Authy, 1Password, etc. Sin dependencias externas. El secreto y los códigos de recuperación viven cifrados en users.
 */
final class TwoFactorService
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const DIGITS = 6;
    private const PERIOD = 30;
    private const RECOVERY_CODES = 8;
    /** Pasos de 30 s que se aceptan a cada lado del actual (desfase de reloj del móvil). */
    private const WINDOW = 1;

    public function __construct(private readonly SecurityEventRecorder $events)
    {
    }

    /** Código TOTP para un instante (público para los tests). */
    public function codeAt(string $secret, int $timestamp) : string
    {
        $counter = intdiv($timestamp, self::PERIOD);
        $hash = hash_hmac('sha1', pack('J', $counter), $this->base32Decode($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);

        return str_pad((string) ($value % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /** Códigos de un solo uso (XXXXX-XXXXX) para entrar si se pierde el móvil. */
    public function generateRecoveryCodes() : array
    {
        return collect(range(1, self::RECOVERY_CODES))
            ->map(fn () => strtolower(bin2hex(random_bytes(5))))
            ->map(fn (string $c) => substr($c, 0, 5) . '-' . substr($c, 5))
            ->all();
    }

    public function generateSecret() : string
    {
        return $this->base32Encode(random_bytes(20));
    }

    public function otpauthUri(User $user, string $secret) : string
    {
        $issuer = (string) config('app.name', 'Playrke');
        $label = rawurlencode($issuer . ':' . ($user->email ?? $user->username));

        return "otpauth://totp/{$label}?secret={$secret}&issuer=" . rawurlencode($issuer) . '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::PERIOD;
    }

    public function secondsUntilRetry(User $user) : int
    {
        return RateLimiter::availableIn($this->attemptsKey($user));
    }

    /**
     * Intentos de verificación fallidos: máx. 5 cada 5 min por usuario (fuerza bruta de un código de 6 dígitos).
     */
    public function tooManyAttempts(User $user) : bool
    {
        return RateLimiter::tooManyAttempts($this->attemptsKey($user), 5);
    }

    /**
     * Valida un código TOTP o uno de recuperación contra el usuario (con límite de intentos y sin reutilizar un TOTP
     * ya usado). Registra los fallos. No inicia sesión ni cambia nada más: eso es del llamador.
     */
    public function verify(User $user, string $code) : bool
    {
        $code = trim($code);

        if ($code === '' || $this->tooManyAttempts($user) || ! $user->two_factor_secret) {
            return false;
        }

        if (preg_match('/^\d{6}$/', $code) === 1 && $this->verifyTotp($user, $code)) {
            RateLimiter::clear($this->attemptsKey($user));

            return true;
        }

        if ($this->consumeRecoveryCode($user, $code)) {
            RateLimiter::clear($this->attemptsKey($user));
            $this->events->record($user, UserSecurityEvent::TWO_FACTOR_RECOVERY_USED, null, ['remaining' => count($user->fresh()->two_factor_recovery_codes ?? [])]);

            return true;
        }

        RateLimiter::hit($this->attemptsKey($user), 300);
        $this->events->record($user, UserSecurityEvent::TWO_FACTOR_FAILED);

        return false;
    }

    /** Valida el primer código al activar (misma regla que verify, sin códigos de recuperación). */
    public function verifyTotp(User $user, string $code) : bool
    {
        $secret = (string) $user->two_factor_secret;
        if ($secret === '') {
            return false;
        }

        $now = time();
        for ($i = -self::WINDOW; $i <= self::WINDOW; $i++) {
            $step = intdiv($now, self::PERIOD) + $i;
            if (hash_equals($this->codeAt($secret, $step * self::PERIOD), $code)) {
                // Un TOTP no se acepta dos veces (quien lo viera por encima del hombro no puede reutilizarlo).
                return Cache::add("2fa:used:{$user->id}:{$step}", 1, self::PERIOD * (2 * self::WINDOW + 2));
            }
        }

        return false;
    }

    private function attemptsKey(User $user) : string
    {
        return '2fa-attempts|' . $user->id;
    }

    private function base32Decode(string $input) : string
    {
        $bits = '';
        foreach (str_split(strtoupper(rtrim($input, '='))) as $char) {
            $pos = strpos(self::ALPHABET, $char);
            if ($pos === false) {
                continue;
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }

    private function base32Encode(string $data) : string
    {
        $bits = '';
        foreach (str_split($data) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        }

        return $out;
    }

    private function consumeRecoveryCode(User $user, string $code) : bool
    {
        $codes = $user->two_factor_recovery_codes ?? [];
        $needle = strtolower($code);

        foreach ($codes as $i => $stored) {
            if (hash_equals((string) $stored, $needle)) {
                unset($codes[$i]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();

                return true;
            }
        }

        return false;
    }
}
