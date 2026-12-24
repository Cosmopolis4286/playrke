<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Models\User;

/**
 * Nombre con el que un jugador se muestra a los demás en Stop. Nunca el nombre y apellido
 * reales: las salas públicas las ve cualquiera con sesión, así que se usa el usuario.
 */
final class StopDisplayName
{
    public static function for(User $user, string $fallback = 'Jugador') : string
    {
        return trim((string) ($user->username ?? '')) ?: (trim((string) ($user->first_name ?? '')) ?: $fallback);
    }
}
