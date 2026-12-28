<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Models\TriviaQuestion;

/**
 * Reglas de integridad de una pregunta del banco que la validación de formato no cubre. Una pregunta que las incumple
 * es injugable (nadie puede acertarla, o dos opciones iguales) o ensucia el banco (duplicadas), y en una sala con premio
 * eso es un reclamo asegurado. Las usan crear, editar e importar.
 */
final class TriviaQuestionValidator
{
    /** Texto comparable: sin mayúsculas, sin espacios de más. */
    public static function normalize(string $text) : string
    {
        return preg_replace('/\s+/u', ' ', mb_strtolower(trim($text), 'UTF-8')) ?? '';
    }

    /**
     * @param array<int, mixed> $options
     *
     * @return list<string> problemas encontrados (vacío = válida)
     */
    public static function problems(array $options, int $correctIndex) : array
    {
        $problems = [];
        $options = array_values($options);

        if ($correctIndex < 0 || $correctIndex >= count($options)) {
            $problems[] = 'El índice de respuesta correcta excede el número de opciones.';
        }

        $seen = [];
        foreach ($options as $option) {
            $key = self::normalize((string) $option);
            if ($key === '') {
                $problems[] = 'Hay una opción vacía.';

                break;
            }
            if (isset($seen[$key])) {
                $problems[] = 'Hay opciones repetidas: dos opciones no pueden ser iguales.';

                break;
            }
            $seen[$key] = true;
        }

        return $problems;
    }

    /** ¿Ya hay una pregunta (no eliminada) con el mismo texto? `$ignoreId` excluye a la que se está editando. */
    public static function textExists(string $text, ?string $ignoreId = null) : bool
    {
        return TriviaQuestion::query()
            ->whereRaw("regexp_replace(lower(btrim(question_text)), '\\s+', ' ', 'g') = ?", [self::normalize($text)])
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();
    }
}
