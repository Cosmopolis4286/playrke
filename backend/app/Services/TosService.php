<?php

namespace App\Services;

use App\Models\TosVersion;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

final class TosService
{
    private const CACHE_KEY = 'tos:current_version_id';
    private const CACHE_KEY_STRING = 'tos:current_version_string';
    private const CACHE_TTL = 3600; // 1 hora

    /**
     * Registra la aceptación explícita del usuario con trazabilidad legal:
     * versión, timestamp e IP.
     */
    public function accept(User $user, string $ip) : void
    {
        $current = $this->currentVersion();

        if (! $current) {
            return;
        }

        $user->update([
            'tos_accepted_version' => $current->version,
            'tos_accepted_at' => now(),
            'tos_accepted_ip' => $ip,
        ]);

        app(\App\Services\Security\SecurityEventRecorder::class)->recordConsent(
            $user,
            \App\Models\UserConsentEvent::TYPE_TOS,
            'accepted',
            (string) $current->version,
            'banner',
        );
    }

    public function currentVersion() : ?TosVersion
    {
        $id = Cache::remember(self::CACHE_KEY, self::CACHE_TTL, fn () => TosVersion::current()?->id);

        return $id ? TosVersion::find($id) : null;
    }

    /**
     * Se consulta en cada petición autenticada (RequireTosAcceptance): se cachea el texto de la versión y no solo el id,
     * para no hacer un find() por petición. '' = no hay TOS vigente (el null no se puede cachear).
     */
    public function currentVersionString() : ?string
    {
        $version = Cache::remember(self::CACHE_KEY_STRING, self::CACHE_TTL, fn () => (string) ($this->currentVersion()?->version ?? ''));

        return $version === '' ? null : $version;
    }

    public function invalidateCache() : void
    {
        Cache::forget(self::CACHE_KEY); // 'tos:current_version_id'
        Cache::forget(self::CACHE_KEY_STRING);
    }

    /**
     * ¿El usuario necesita aceptar (o re-aceptar) los TOS?
     */
    public function needsAcceptance(User $user) : bool
    {
        $current = $this->currentVersionString();

        return $user->tosNeedsRenewal($current);
    }
}
