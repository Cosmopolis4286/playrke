<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopAnswerStatus;
use App\Domains\Games\Stop\Models\StopCategory;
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

    /** @return array{status: StopAnswerStatus, reason: ?string, canonical: ?string} */
    public function validate(string $letter, string $categoryId, string $normalized, ?string $locale = null) : array
    {
        return $this->validateMany($letter, [['category_id' => $categoryId, 'normalized' => $normalized]], $locale)[0];
    }

    /**
     * Valida varias respuestas de una ronda con una sola consulta al diccionario.
     *
     * @param list<array{category_id: string, normalized: string}> $items
     *
     * @return array<int, array{status: StopAnswerStatus, reason: ?string, canonical: ?string}> mismas posiciones que $items.
     *                                                                                          `canonical`: la palabra del diccionario con la que se acepta un plural (para puntuar «gato» y «gatos» como la misma); null si no aplica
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

        $plurals = $this->pluralLookup($candidates, $known, $locale);

        $results = [];
        foreach ($items as $index => $item) {
            $key = $item['category_id'] . '|' . $item['normalized'];
            $results[$index] = $this->decide($upper, $item['normalized'], $known[$key] ?? null, $plurals[$key] ?? null);
        }

        return $results;
    }

    /** @return array{status: StopAnswerStatus, reason: ?string, canonical: ?string} */
    private function decide(string $upperLetter, string $normalized, ?string $dictionaryStatus, ?string $pluralOf = null) : array
    {
        if ($normalized === '') {
            return ['status' => StopAnswerStatus::INVALID, 'reason' => self::REASON_EMPTY, 'canonical' => null];
        }

        if (StopWordNormalizer::firstLetter($normalized) !== $upperLetter) {
            return ['status' => StopAnswerStatus::INVALID, 'reason' => self::REASON_WRONG_LETTER, 'canonical' => null];
        }

        // Lista de palabras prohibidas (configurable): nunca puntúan y no se enseñan a los demás jugadores.
        if (in_array($normalized, (array) config('stop.blocked_words'), true)) {
            return ['status' => StopAnswerStatus::INVALID, 'reason' => self::REASON_BLOCKED_WORD, 'canonical' => null];
        }

        if ($dictionaryStatus === 'approved') {
            return ['status' => StopAnswerStatus::VALID, 'reason' => null, 'canonical' => null];
        }

        if ($dictionaryStatus === 'rejected') {
            return ['status' => StopAnswerStatus::INVALID, 'reason' => self::REASON_REJECTED_WORD, 'canonical' => null];
        }

        if ($pluralOf !== null) {
            return ['status' => StopAnswerStatus::VALID, 'reason' => null, 'canonical' => $pluralOf];
        }

        return config('stop.unknown_word_policy') === 'accept'
            ? ['status' => StopAnswerStatus::VALID, 'reason' => self::REASON_UNKNOWN_WORD, 'canonical' => null]
            : ['status' => StopAnswerStatus::PENDING_REVIEW, 'reason' => self::REASON_UNKNOWN_WORD, 'canonical' => null];
    }

    /**
     * Plurales cuyo singular está APROBADO en el diccionario de la categoría («gatos» con «gato»): valen como esa palabra.
     * Solo se consulta para lo que no está en el diccionario tal cual, así que la ruta normal no paga nada. Una palabra
     * que el diccionario ya decidió (aprobada o rechazada) manda siempre (una pendiente aún no decide nada); y no se aplica a categorías donde el plural no
     * tiene sentido (países, ciudades, nombres: «Colombias»).
     *
     * @param list<array{category_id: string, normalized: string}> $candidates
     * @param array<string, string>                                $known      `categoría|palabra` ya encontradas
     *
     * @return array<string, string> `categoría|plural` → singular aprobado
     */
    private function pluralLookup(array $candidates, array $known, string $locale) : array
    {
        if (! config('stop.plural_folding.enabled')) {
            return [];
        }

        $formsOf = [];
        foreach ($candidates as $item) {
            $key = $item['category_id'] . '|' . $item['normalized'];
            if (! in_array($known[$key] ?? null, ['approved', 'rejected'], true) && ($forms = StopWordNormalizer::singularForms($item['normalized'], $locale)) !== []) {
                $formsOf[$key] = [$item['category_id'], $forms];
            }
        }
        if ($formsOf === []) {
            return [];
        }

        $skipped = StopCategory::query()->whereIn('id', array_unique(array_column($formsOf, 0)))
            ->whereIn('slug', (array) config('stop.plural_folding.skip_categories'))->pluck('id')->map(fn ($id) => (string) $id)->all();
        $formsOf = array_filter($formsOf, fn (array $f) => ! in_array((string) $f[0], $skipped, true));
        if ($formsOf === []) {
            return [];
        }

        $approved = [];
        StopWord::query()->where('locale', $locale)->where('status', 'approved')
            ->whereIn('category_id', array_unique(array_column($formsOf, 0)))
            ->whereIn('word', array_unique(array_merge(...array_column($formsOf, 1))))
            ->get(['category_id', 'word'])
            ->each(function(StopWord $w) use (&$approved) : void {
                $approved[$w->category_id . '|' . $w->word] = true;
            });

        $found = [];
        foreach ($formsOf as $key => [$categoryId, $forms]) {
            foreach ($forms as $form) {
                if (isset($approved[$categoryId . '|' . $form])) {
                    $found[$key] = $form;

                    break;
                }
            }
        }

        return $found;
    }
}
