<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Exceptions\StopException;
use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Models\StopWord;
use App\Support\ShortCache;

/**
 * Elige la letra y las categorías de la siguiente ronda: solo cuentan las categorías activas (y las que eligió el anfitrión)
 * con suficientes palabras aprobadas para esa letra en el idioma de la sala, así ninguna ronda sale imposible.
 */
final class StopRoundSelector
{
    public function __construct(private readonly StopLetterPicker $letters)
    {
    }

    /**
     * @return array{0: string, 1: list<string>} letra y ids de categoría
     *
     * @throws StopException si no hay categorías suficientes
     */
    public function select(StopGame $game, StopRoom $room) : array
    {
        $eligible = StopCategory::query()
            ->where('is_active', true)
            ->when(! $room->hard_letters, fn ($q) => $q->where('difficulty', 'normal'))
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();

        // Si el anfitrión eligió categorías, se juega solo con ellas (las que sigan activas); si ya no alcanzan, se sortea como siempre.
        if (! empty($room->category_ids)) {
            $chosen = array_values(array_intersect($eligible, array_map('strval', $room->category_ids)));
            if (count($chosen) >= $room->categories_per_round) {
                $eligible = $chosen;
            }
        }

        // Se prefieren las categorías con palabras aprobadas en el idioma de la sala (las de apellido, comida, etc. son solo en
        // español: una sala en inglés no puede puntuar «Apellido»). Si no alcanzan, se usan todas las activas (una categoría
        // creada a mano se sostiene con el consenso de los jugadores).
        $withWords = $this->withWordsIn((string) $room->locale, $eligible);
        if (count($withWords) >= $room->categories_per_round) {
            $eligible = $withWords;
        }

        if (count($eligible) < $room->categories_per_round) {
            throw StopException::notEnoughCategories();
        }

        $used = StopRound::query()->where('game_id', $game->id)->pluck('letter')->all();

        return $this->chooseLetterAndCategories($room, $eligible, $used);
    }

    /**
     * Elige letra y categorías juntas: solo cuentan las categorías con suficientes palabras
     * aprobadas para esa letra (`stop.min_words_per_letter`), así ninguna ronda sale imposible.
     * Si el diccionario aún no alcanza para ninguna letra, cae al sorteo libre.
     *
     * @param list<string> $eligible categorías activas
     * @param list<string> $used     letras ya usadas en la partida
     *
     * @return array{0: string, 1: list<string>}
     */
    private function chooseLetterAndCategories(StopRoom $room, array $eligible, array $used) : array
    {
        $candidates = $this->letters->candidates($used, (bool) $room->hard_letters, $room->locale);
        $min = max(1, (int) config('stop.min_words_per_letter'));

        $coverage = $this->letterCoverage((string) $room->locale, $eligible, $min);

        foreach ($candidates as $letter) {
            $playable = $coverage[$letter] ?? [];
            if (count($playable) >= $room->categories_per_round) {
                shuffle($playable);

                return [$letter, array_slice($playable, 0, $room->categories_per_round)];
            }
        }

        shuffle($eligible);

        return [$candidates[0], array_slice($eligible, 0, $room->categories_per_round)];
    }

    /**
     * Categorías con palabras suficientes para cada letra del idioma. Es un GROUP BY sobre el diccionario aprobado que se
     * hacía en cada inicio de ronda, con la partida bloqueada (188 ms con 120 000 palabras, y crece con la carga masiva);
     * el diccionario casi no cambia, así que se guarda unos minutos (`stop.letters_cache_seconds`; 0 no cachea). Una palabra
     * recién aprobada tarda como mucho ese tiempo en contar para elegir letra.
     *
     * @param list<string> $eligible categorías activas
     *
     * @return array<string, list<string>> letra → categorías jugables
     */
    private function letterCoverage(string $locale, array $eligible, int $min) : array
    {
        $cfg = (array) (config('stop.letters.' . $locale) ?? config('stop.letters.' . config('stop.default_locale')));
        $letters = array_values(array_unique(array_merge((array) ($cfg['classic'] ?? []), (array) ($cfg['hard'] ?? []))));
        sort($eligible);

        return ShortCache::remember(
            'stop:letter-coverage:' . $locale . ':' . $min . ':' . md5(implode(',', $eligible)),
            (int) config('stop.letters_cache_seconds'),
            fn () => StopWord::query()
                ->where('locale', $locale)->where('status', 'approved')
                ->whereIn('letter', $letters)->whereIn('category_id', $eligible)
                ->selectRaw('letter, category_id')->groupBy('letter', 'category_id')->havingRaw('COUNT(*) >= ?', [$min])
                ->get()
                ->groupBy('letter')
                ->map(fn ($rows) => $rows->pluck('category_id')->map(fn ($id) => (string) $id)->all())
                ->all(),
        );
    }

    /**
     * @param list<string> $eligible
     *
     * @return list<string> las categorías con alguna palabra aprobada en `$locale` (guardado como la cobertura de letras)
     */
    private function withWordsIn(string $locale, array $eligible) : array
    {
        sort($eligible);
        $withWords = ShortCache::remember(
            'stop:categories-with-words:' . $locale . ':' . md5(implode(',', $eligible)),
            (int) config('stop.letters_cache_seconds'),
            fn () => StopWord::query()->where('locale', $locale)->where('status', 'approved')->whereIn('category_id', $eligible)
                ->distinct()->pluck('category_id')->map(fn ($id) => (string) $id)->all(),
        );

        return array_values(array_intersect($eligible, $withWords));
    }
}
