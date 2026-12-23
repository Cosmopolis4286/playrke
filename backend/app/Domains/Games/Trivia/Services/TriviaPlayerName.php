<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

/**
 * Nombre con el que un jugador aparece ante OTROS jugadores en Trivia (sala de espera, marcador, resultados,
 * rivales de Battle, eventos en tiempo real): solo el nombre de usuario, nunca nombre y apellido.
 * Las vistas de administración sí pueden mostrar el nombre completo.
 */
final class TriviaPlayerName
{
    public const FALLBACK = 'Jugador';

    /** Para un usuario ya cargado (Eloquent o stdClass). */
    public static function forUser(object $user) : string
    {
        $username = trim((string) ($user->username ?? ''));

        return $username !== '' ? $username : self::FALLBACK;
    }

    /** Expresión SQL equivalente, para consultas sobre la tabla users. */
    public static function sql() : string
    {
        return "COALESCE(NULLIF(TRIM(username), ''), '" . self::FALLBACK . "')";
    }
}
