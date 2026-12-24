<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopAnswerStatus;
use App\Domains\Games\Stop\Models\StopWord;

/**
 * Validación en capas (docs/domains/STOP.md §3). Esta fase cubre:
 * 1) normalización, 2) regla de la letra y 3) diccionario por categoría.
 * La votación de jugadores, el aprendizaje y la moderación llegan después: una
 * palabra desconocida queda `pending_review` (o se acepta, según
 * config('stop.unknown_word_policy')).
 */
final class StopAnswerValidator
{
    public const REASON_BLOCKED_WORD = 'blocked_word';
    public const REASON_EMPTY = 'empty';
    public const REASON_REJECTED_WORD = 'rejected_word';
    /** Palabra fuera del diccionario que escribieron varios jugadores de la ronda: vale, y queda en cola para votarla. */
    public const REASON_UNKNOWN_CONSENSUS = 'unknown_word_consensus';
    public const REASON_UNKNOWN_WORD = 'unknown_word';
    public const REASON_WRONG_LETTER = 'wrong_letter';

    /** @return array{status: StopAnswerStatus, reason: ?string} */
    public function validate(string $letter, string $categoryId, string $normalized, ?string $locale = null) : array
    {
        return $this->validateMany($letter, [['category_id' => $categoryId, 'normalized' => $normalized]], $locale)[0];
    }

    /**
     * Valida varias respuestas de una ronda con una sola consulta al diccionario.
     *
     * @param list<array{category_id: string, normalized: string}> $items
     *
     * @return array<int, array{status: StopAnswerStatus, reason: ?string}> mismas posiciones que $items
     */
    public function validateMany(string $letter, array $items, ?string $locale = null) : array
    {
        $locale ??= (string) config('stop.default_locale');
        $upper = mb_strtoupper($letter, 'UTF-8');

        $candidates = array_values(array_filter($items, fn (array $i) => $i['normalized'] !== '' && StopWordNormalizer::firstLetter($i['normalized']) === $upper));
        $known = [];
        if ($candidates !== []) {
            StopWord::query()->where('locale', $locale)
                ->whereIn('category_id', array_unique(array_column($candidates, 'category_id')))
                ->whereIn('word', array_unique(array_column($candidates, 'normalized')))
                ->get(['category_id', 'word', 'status'])
                ->each(function(StopWord $w) use (&$known) : void {
                    $known[$w->category_id . '|' . $w->word] = $w->status;
                });
        }

        $results = [];
        foreach ($items as $index => $item) {
            $results[$index] = $this->decide($upper, $item['normalized'], $known[$item['category_id'] . '|' . $item['normalized']] ?? null);
        }

        return $results;
    }

    /** @return array{status: StopAnswerStatus, reason: ?string} */
    private function decide(string $upperLetter, string $normalized, ?string $dictionaryStatus) : array
    {
        if ($normalized === '') {
            return ['status' => StopAnswerStatus::INVALID, 'reason' => self::REASON_EMPTY];
        }

        if (StopWordNormalizer::firstLetter($normalized) !== $upperLetter) {
            return ['status' => StopAnswerStatus::INVALID, 'reason' => self::REASON_WRONG_LETTER];
        }

        // Lista de palabras prohibidas (configurable): nunca puntúan y no se enseñan a los demás jugadores.
        if (in_array($normalized, (array) config('stop.blocked_words'), true)) {
            return ['status' => StopAnswerStatus::INVALID, 'reason' => self::REASON_BLOCKED_WORD];
        }

        if ($dictionaryStatus === 'approved') {
            return ['status' => StopAnswerStatus::VALID, 'reason' => null];
        }

        if ($dictionaryStatus === 'rejected') {
            return ['status' => StopAnswerStatus::INVALID, 'reason' => self::REASON_REJECTED_WORD];
        }

        return config('stop.unknown_word_policy') === 'accept'
            ? ['status' => StopAnswerStatus::VALID, 'reason' => self::REASON_UNKNOWN_WORD]
            : ['status' => StopAnswerStatus::PENDING_REVIEW, 'reason' => self::REASON_UNKNOWN_WORD];
    }
}
