<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Exceptions\StopException;
use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopWord;
use App\Support\ShortCache;

/**
 * Categorías que un anfitrión puede elegir para su sala: activas, de dificultad normal y con palabras aprobadas en el
 * idioma de la sala (una categoría solo en español no se ofrece ni se acepta en una sala en inglés).
 */
final class StopCategoryCatalog
{
    /** @return list<array{id: string, slug: string, name: string, name_es: string}> */
    public function forLocale(string $locale) : array
    {
        return ShortCache::remember(
            'stop:category-catalog:' . $locale,
            (int) config('stop.letters_cache_seconds'),
            function() use ($locale) : array {
                $withWords = StopWord::query()->where('locale', $locale)->where('status', 'approved')->distinct()->pluck('category_id')->all();

                return StopCategory::query()->where('is_active', true)->where('difficulty', 'normal')->whereIn('id', $withWords)->orderBy('name')
                    ->get(['id', 'slug', 'name', 'name_es'])
                    ->map(fn (StopCategory $c) => ['id' => (string) $c->id, 'slug' => $c->slug, 'name' => $c->name, 'name_es' => $c->name_es ?: $c->name])
                    ->all();
            },
        );
    }

    /**
     * Convierte los slugs elegidos en ids y valida la elección. Sin elección (null o vacío) devuelve null: se sortea entre todas.
     *
     * @param list<string>|null $slugs
     *
     * @return list<string>|null
     */
    public function resolve(?array $slugs, string $locale, int $perRound) : ?array
    {
        $slugs = array_values(array_unique(array_filter((array) $slugs, 'is_string')));
        if ($slugs === []) {
            return null;
        }

        $byslug = collect($this->forLocale($locale))->keyBy('slug');
        $ids = [];
        foreach ($slugs as $slug) {
            if (! $byslug->has($slug)) {
                throw StopException::invalidCategorySelection();
            }
            $ids[] = $byslug[$slug]['id'];
        }
        if (count($ids) < $perRound) {
            throw StopException::invalidCategorySelection();
        }

        return $ids;
    }
}
