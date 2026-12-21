<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

/**
 * Única fórmula de puntos de una respuesta de Trivia.
 *
 * Una respuesta correcta vale POINTS_BASE más hasta POINTS_SPEED_BONUS según lo
 * rápido que se respondió respecto del plazo efectivo del jugador. Los
 * modificadores (hoy solo doble puntaje) se aplican sobre ese total. Una
 * respuesta incorrecta o tardía vale 0.
 *
 * Es una función pura: no lee Redis ni PostgreSQL. Cualquier regla futura que
 * altere puntos (p. ej. modos competitivos) debe pasar por aquí, para no tener
 * la fórmula repartida en varios sitios.
 */
final class TriviaAnswerScorer
{
    public const POINTS_BASE = 1000;
    public const POINTS_SPEED_BONUS = 500;

    /**
     * @return array{points: int, base: int, speed_bonus: int, multiplier: int}
     */
    public static function score(
        bool $isCorrect,
        int $responseTimeMs,
        int $effectiveTimeLimitMs,
        bool $doublePoints = false,
    ) : array {
        if (! $isCorrect) {
            return ['points' => 0, 'base' => 0, 'speed_bonus' => 0, 'multiplier' => 1];
        }

        $speedFactor = max(0.0, 1.0 - ($responseTimeMs / max(1, $effectiveTimeLimitMs)));
        $total = (int) round(self::POINTS_BASE + self::POINTS_SPEED_BONUS * $speedFactor);
        $multiplier = $doublePoints ? 2 : 1;

        return [
            'points' => $total * $multiplier,
            'base' => self::POINTS_BASE,
            'speed_bonus' => $total - self::POINTS_BASE,
            'multiplier' => $multiplier,
        ];
    }
}
