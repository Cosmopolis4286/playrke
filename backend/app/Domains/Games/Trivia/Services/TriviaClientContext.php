<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

/** Dispositivo, red y retraso de una respuesta, para medir si la conexión penaliza a algunos jugadores. */
final class TriviaClientContext
{
    /** Valores de navigator.connection.effectiveType que se aceptan. */
    public const NETWORK_TYPES = ['slow-2g', '2g', '3g', '4g'];

    /** Clase de dispositivo a partir del user-agent: mobile | tablet | desktop | other (sin user-agent: null). */
    public static function device(?string $userAgent) : ?string
    {
        if ($userAgent === null || trim($userAgent) === '') {
            return null;
        }

        if (preg_match('/iPad|Tablet|PlayBook|Silk/i', $userAgent) || (preg_match('/Android/i', $userAgent) && ! preg_match('/Mobile/i', $userAgent))) {
            return 'tablet';
        }

        if (preg_match('/Mobi|iPhone|iPod|Android/i', $userAgent)) {
            return 'mobile';
        }

        return preg_match('/Mozilla|Chrome|Safari|Firefox|Edg|Opera/i', $userAgent) ? 'desktop' : 'other';
    }

    /**
     * Retraso aproximado de la respuesta: lo que midió el servidor (sin tope) menos lo que reportó el cliente,
     * nunca negativo. Incluye la llegada de la pregunta y de la respuesta, por eso es una cota, no un ping exacto.
     */
    public static function netDelayMs(int $serverElapsedMs, int $clientReportedMs) : int
    {
        return max(0, $serverElapsedMs - max(0, $clientReportedMs));
    }

    /** Solo se guardan valores conocidos: el cliente es quien lo envía. */
    public static function networkType(mixed $value) : ?string
    {
        return is_string($value) && in_array($value, self::NETWORK_TYPES, true) ? $value : null;
    }
}
