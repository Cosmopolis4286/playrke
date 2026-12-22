<?php

declare(strict_types=1);

namespace App\Services\Acquisition;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Guarda de dónde llegó cada registro (utm, dominio de referencia, dispositivo) y marca
 * el primer depósito acreditado. Es trazabilidad: nunca debe romper el registro ni el pago.
 */
final class SignupAttributionService
{
    /** Normaliza un valor de campaña: minúsculas, solo [a-z0-9._-], recortado. */
    public static function clean(mixed $value, int $max = 60) : ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $v = preg_replace('/[^a-z0-9._-]+/', '-', mb_strtolower(trim($value))) ?? '';
        $v = trim($v, '-');

        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    /** Solo el dominio del referrer (sin ruta ni parámetros) y nunca el propio sitio. */
    public static function referrerHost(mixed $url) : ?string
    {
        if (! is_string($url) || $url === '') {
            return null;
        }
        $host = parse_url(str_contains($url, '://') ? $url : "https://{$url}", PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }
        $host = mb_strtolower(preg_replace('/^www\./', '', $host));
        if (! preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $host)) {
            return null;
        }
        $own = parse_url((string) config('app.url'), PHP_URL_HOST);
        if (is_string($own) && $host === mb_strtolower(preg_replace('/^www\./', '', $own))) {
            return null;
        }

        return mb_substr($host, 0, 120);
    }

    public function recordSignup(User $user, Request $request) : void
    {
        try {
            $a = (array) $request->input('attribution', []);
            $source = self::clean($a['source'] ?? null);
            $referrer = self::referrerHost($a['referrer'] ?? null);
            $source ??= $user->referred_by_user_id ? 'referral' : ($referrer ?? 'direct');
            $ua = (string) $request->userAgent();

            DB::table('users')->where('id', $user->id)->update([
                'signup_source' => $source,
                'signup_medium' => self::clean($a['medium'] ?? null),
                'signup_campaign' => self::clean($a['campaign'] ?? null, 100),
                'signup_referrer' => $referrer,
                'signup_device' => preg_match('/Mobi|Android|iPhone|iPad/i', $ua) ? 'mobile' : ($ua !== '' ? 'web' : 'other'),
            ]);
        } catch (Throwable $e) {
            Log::warning('[SignupAttribution] No se pudo guardar la atribución', ['error' => $e->getMessage()]);
        }
    }

    /** Marca el primer depósito acreditado (solo la primera vez). */
    public static function markFirstDeposit(string|int $userId, mixed $at = null) : void
    {
        try {
            User::withTrashed()->whereKey($userId)->whereNull('first_deposit_at')
                ->update(['first_deposit_at' => $at ?? now()]);
        } catch (Throwable $e) {
            Log::warning('[SignupAttribution] No se pudo marcar el primer depósito', ['user_id' => (string) $userId, 'error' => $e->getMessage()]);
        }
    }
}
