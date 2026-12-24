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
    public const REASON_EMPTY = 'empty';
    public const REASON_REJECTED_WORD = 'rejected_word';
    public const REASON_UNKNOWN_WORD = 'unknown_word';
    public const REASON_WRONG_LETTER = 'wrong_letter';

    /** @return array{status: StopAnswerStatus, reason: ?string} */
    public function validate(string $letter, string $categoryId, string $normalized, ?string $locale = null) : array
    {
        if ($normalized === '') {
            return ['status' => StopAnswerStatus::INVALID, 'reason' => self::REASON_EMPTY];
        }

        if (StopWordNormalizer::firstLetter($normalized) !== mb_strtoupper($letter, 'UTF-8')) {
            return ['status' => StopAnswerStatus::INVALID, 'reason' => self::REASON_WRONG_LETTER];
        }

        $word = StopWord::query()->where('category_id', $categoryId)->where('locale', $locale ?? config('stop.default_locale'))->where('word', $normalized)->first(['status']);

        if ($word?->status === 'approved') {
            return ['status' => StopAnswerStatus::VALID, 'reason' => null];
        }

        if ($word?->status === 'rejected') {
            return ['status' => StopAnswerStatus::INVALID, 'reason' => self::REASON_REJECTED_WORD];
        }

        return config('stop.unknown_word_policy') === 'accept'
            ? ['status' => StopAnswerStatus::VALID, 'reason' => self::REASON_UNKNOWN_WORD]
            : ['status' => StopAnswerStatus::PENDING_REVIEW, 'reason' => self::REASON_UNKNOWN_WORD];
    }
}
