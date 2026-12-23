<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Models\User;
use App\Models\UserConsentEvent;
use App\Models\UserSecurityEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Registra eventos de seguridad y consentimientos. Es solo trazabilidad: si falla
 * se deja un aviso en el log y NUNCA se interrumpe el flujo del usuario.
 */
final class SecurityEventRecorder
{

    public function record(?User $user, string $event, ?Request $request = null, array $metadata = [], ?string $identifier = null) : void
    {
        try {
            $request ??= request();
            $ip = $request?->ip();
            $userId = $user?->id !== null ? (string) $user->id : null;

            $isNewIp = false;
            if ($event === UserSecurityEvent::LOGIN_SUCCESS && $userId !== null && $ip !== null) {
                // Primer acceso desde esta IP (solo cuenta si ya había accesos previos: el primero de todos no es «nuevo»).
                $history = UserSecurityEvent::where('user_id', $userId)->where('event', UserSecurityEvent::LOGIN_SUCCESS);
                $isNewIp = $history->exists() && ! (clone $history)->where('ip_address', $ip)->exists();
            }

            if ($event === UserSecurityEvent::LOGIN_SUCCESS && $userId !== null) {
                // Día de actividad para retención/cohortes (idempotente por usuario y día).
                \Illuminate\Support\Facades\DB::table('user_activity_days')->insertOrIgnore(['user_id' => $userId, 'activity_date' => now()->toDateString()]);
            }

            UserSecurityEvent::create([
                'user_id' => $userId,
                'event' => $event,
                'identifier' => $identifier !== null ? mb_substr($identifier, 0, 120) : null,
                'ip_address' => $ip,
                'user_agent' => $request?->userAgent() !== null ? mb_substr((string) $request->userAgent(), 0, 255) : null,
                'device' => $this->device($request?->userAgent()),
                'is_new_ip' => $isNewIp,
                'metadata' => $metadata ?: null,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('[SecurityEventRecorder] No se pudo registrar el evento', ['event' => $event, 'error' => $e->getMessage()]);
        }
    }

    public function recordConsent(User $user, string $type, string $action = 'accepted', ?string $version = null, ?string $source = null, ?Request $request = null) : void
    {
        try {
            $request ??= request();
            UserConsentEvent::create([
                'user_id' => (string) $user->id,
                'type' => $type,
                'action' => $action,
                'document_version' => $version,
                'source' => $source,
                'ip_address' => $request?->ip(),
                'user_agent' => $request?->userAgent() !== null ? mb_substr((string) $request->userAgent(), 0, 255) : null,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('[SecurityEventRecorder] No se pudo registrar el consentimiento', ['type' => $type, 'error' => $e->getMessage()]);
        }
    }

    private function device(?string $userAgent) : ?string
    {
        if ($userAgent === null || $userAgent === '') {
            return null;
        }

        return preg_match('/Mobi|Android|iPhone|iPad/i', $userAgent) ? 'mobile' : (preg_match('/Mozilla|Chrome|Safari|Firefox|Edg/i', $userAgent) ? 'web' : 'other');
    }
}
