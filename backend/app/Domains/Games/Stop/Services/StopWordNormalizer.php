<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

/**
 * Normaliza una palabra para compararla: minúsculas, sin tildes ni signos, sin
 * espacios dobles. La Ñ se conserva: en español es una letra distinta de la N.
 */
final class StopWordNormalizer
{
    private const ACCENTS = [
        'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a',
        'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
        'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o',
        'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
    ];

    /** Primera letra de la palabra normalizada, en mayúscula ('' si está vacía). */
    public static function firstLetter(string $normalized) : string
    {
        return $normalized === '' ? '' : mb_strtoupper(mb_substr($normalized, 0, 1, 'UTF-8'), 'UTF-8');
    }

    public static function normalize(string $word) : string
    {
        $word = mb_strtolower(trim($word), 'UTF-8');
        $word = strtr($word, self::ACCENTS);
        $word = (string) preg_replace('/[^a-zñ0-9\s-]/u', '', $word);

        return trim((string) preg_replace('/\s+/u', ' ', $word));
    }
}
