<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\ValueObjects\StopScoringRules;

/**
 * Puntuación pura de una ronda (sin base de datos). Solo cuentan las
 * respuestas válidas:
 *  - Única en su categoría entre los válidos → `solo`.
 *  - Varios válidos, palabra distinta de las demás → `unique`.
 *  - Varios válidos con la misma palabra → `shared` (cada uno).
 *  - Vacía, inválida o pendiente de revisión → 0.
 * Quien pulsó ¡STOP!: +bonus si todas sus respuestas son válidas, −penalización
 * si alguna no lo es.
 *
 * "Solo" significa que nadie más tiene una respuesta VÁLIDA en esa categoría:
 * una respuesta inválida o pendiente de otro jugador no quita el punto extra.
 */
final class StopRoundScorer
{
    /**
     * @param list<array{user_id: string, category_id: string, normalized: string, valid: bool}> $answers
     * @param list<string>                                                                       $categoryIds categorías de la ronda
     * @param list<string>                                                                       $playerIds   jugadores de la partida
     *
     * @return array{answers: array<int, int>, totals: array<string, int>, stop_adjustment: int}
     *                                                                                           `answers`: puntos por índice de respuesta; `totals`: puntos de la ronda por jugador
     */
    public function score(array $answers, array $categoryIds, array $playerIds, StopScoringRules $rules, ?string $stopperId) : array
    {
        $validByCategory = [];
        foreach ($answers as $answer) {
            if ($answer['valid']) {
                $validByCategory[$answer['category_id']][] = $answer['normalized'];
            }
        }

        $points = [];
        $totals = array_fill_keys($playerIds, 0);
        $invalidOf = array_fill_keys($playerIds, false);
        $validCountOf = array_fill_keys($playerIds, 0);

        foreach ($answers as $index => $answer) {
            $user = $answer['user_id'];
            $totals[$user] ??= 0;

            if (! $answer['valid']) {
                $points[$index] = 0;
                $invalidOf[$user] = true;

                continue;
            }

            $words = $validByCategory[$answer['category_id']] ?? [];
            $sameWord = count(array_filter($words, fn (string $w) => $w === $answer['normalized']));

            $points[$index] = match (true) {
                count($words) === 1 => $rules->solo,
                $sameWord > 1 => $rules->shared,
                default => $rules->unique,
            };

            $totals[$user] += $points[$index];
            $validCountOf[$user]++;
        }

        $adjustment = 0;
        if ($stopperId !== null && isset($totals[$stopperId])) {
            $allValid = $validCountOf[$stopperId] === count($categoryIds) && ! $invalidOf[$stopperId];
            $adjustment = $allValid ? $rules->stopBonus : -$rules->stopPenalty;
            $totals[$stopperId] += $adjustment;
        }

        return ['answers' => $points, 'totals' => $totals, 'stop_adjustment' => $adjustment];
    }
}
