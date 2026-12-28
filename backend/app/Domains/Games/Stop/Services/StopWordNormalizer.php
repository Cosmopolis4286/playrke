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

    /**
     * Posibles singulares de una palabra ya normalizada, para aceptar un plural cuyo singular sí está en el diccionario
     * («gatos» → «gato», «leones» → «leon», «peces» → «pez»). Solo palabras sueltas de 4 letras o más: una frase o una
     * palabra corta (gas, mes) no se tocan. Son candidatos: quien llama exige que el singular esté APROBADO.
     *
     * @return list<string>
     */
    public static function singularForms(string $word, string $locale = 'es') : array
    {
        $length = mb_strlen($word, 'UTF-8');
        if ($length < 4 || str_contains($word, ' ') || ! str_ends_with($word, 's')) {
            return [];
        }

        $forms = [];
        $stem = mb_substr($word, 0, $length - 1, 'UTF-8'); // gatos → gato
        if ($locale === 'en' && str_ends_with($word, 'ies') && $length > 4) {
            $forms[] = mb_substr($word, 0, $length - 3, 'UTF-8') . 'y'; // cities → city
        }
        if ($locale !== 'en' && str_ends_with($word, 'ces') && $length > 4) {
            $forms[] = mb_substr($word, 0, $length - 3, 'UTF-8') . 'z'; // peces → pez
        }
        if (str_ends_with($word, 'es') && $length > 4) {
            $forms[] = mb_substr($word, 0, $length - 2, 'UTF-8'); // leones → leon
        }
        $forms[] = $stem;

        return array_values(array_unique($forms));
    }
}
