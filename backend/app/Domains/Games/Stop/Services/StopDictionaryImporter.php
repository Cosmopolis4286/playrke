<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopWord;
use Illuminate\Support\Facades\DB;

/**
 * Carga masiva del diccionario de Stop desde archivos de texto: una palabra por línea en
 * `{directorio}/{idioma}/{slug-de-categoria}.txt` (las generan las fuentes abiertas de `data/stop/build`).
 *
 * Solo AÑADE: una palabra que ya existe en esa categoría e idioma (aprobada, rechazada por la moderación,
 * pendiente o borrada) no se toca, así que lo curado a mano y las decisiones de la comunidad mandan siempre.
 * Es idempotente: correrlo dos veces no cambia nada la segunda.
 */
class StopDictionaryImporter
{
    public const DEFAULT_DIRECTORY = 'database/seeders/data/stop';
    private const MAX_WORD_LENGTH = 80;

    /**
     * @return array{added: int, existing: int, invalid: int, missing_categories: list<string>, by_file: array<string, array{added: int, existing: int, invalid: int}>}
     */
    public function import(?string $directory = null, ?string $locale = null, bool $dryRun = false) : array
    {
        $directory = rtrim($directory ?? base_path(self::DEFAULT_DIRECTORY), '/');
        $result = ['added' => 0, 'existing' => 0, 'invalid' => 0, 'missing_categories' => [], 'by_file' => []];

        foreach ($this->locales($directory, $locale) as $lang) {
            foreach (glob("{$directory}/{$lang}/*.txt") ?: [] as $file) {
                $slug = basename($file, '.txt');
                $category = StopCategory::query()->where('slug', $slug)->first();
                if (! $category) {
                    $result['missing_categories'][] = $slug;

                    continue;
                }

                $stats = $this->importFile($category, $lang, $file, $dryRun);
                $result['by_file']["{$lang}/{$slug}"] = $stats;
                foreach (['added', 'existing', 'invalid'] as $key) {
                    $result[$key] += $stats[$key];
                }
            }
        }
        $result['missing_categories'] = array_values(array_unique($result['missing_categories']));

        return $result;
    }

    /** @return array{added: int, existing: int, invalid: int} */
    private function importFile(StopCategory $category, string $locale, string $file, bool $dryRun) : array
    {
        $stats = ['added' => 0, 'existing' => 0, 'invalid' => 0];
        $known = array_flip(StopWord::withTrashed()->where('category_id', $category->id)->where('locale', $locale)->pluck('word')->all());
        $toAdd = [];

        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $raw = trim(explode('=', $line, 2)[0]);
            $word = StopWordNormalizer::normalize($raw);

            // La línea cruda solo puede llevar letras, espacios y guion: el normalizador borra símbolos y dejaría pasar
            // como palabra, por ejemplo, una dirección web.
            if (preg_match('/^[\p{L} -]+$/u', $raw) !== 1 || $word === '' || mb_strlen($word) > self::MAX_WORD_LENGTH || preg_match('/^[a-zñ][a-zñ0-9 -]*$/u', $word) !== 1) {
                $stats['invalid']++;
            } elseif (isset($known[$word])) {
                $stats['existing']++;
            } else {
                $known[$word] = true; // el mismo archivo no repite palabra
                $toAdd[] = $word;
                $stats['added']++;
            }
        }

        if (! $dryRun && $toAdd !== []) {
            DB::transaction(function() use ($toAdd, $category, $locale) {
                foreach ($toAdd as $word) {
                    StopWord::query()->create([
                        'category_id' => $category->id,
                        'locale' => $locale,
                        'word' => $word,
                        'letter' => StopWordNormalizer::firstLetter($word),
                        'status' => 'approved',
                    ]);
                }
            });
        }

        return $stats;
    }

    /** @return list<string> */
    private function locales(string $directory, ?string $locale) : array
    {
        if ($locale !== null) {
            return [$locale];
        }

        // Solo carpetas de idioma (en, es, …): `build/` guarda el generador y no es un idioma.
        return array_values(array_filter(array_map('basename', glob("{$directory}/*", GLOB_ONLYDIR) ?: []), fn ($d) => preg_match('/^[a-z]{2}$/', $d) === 1));
    }
}
