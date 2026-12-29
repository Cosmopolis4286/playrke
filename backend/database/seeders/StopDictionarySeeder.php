<?php

namespace Database\Seeders;

use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopWord;
use App\Domains\Games\Stop\Services\StopWordNormalizer;
use Illuminate\Database\Seeder;

/**
 * Siembra las categorías y el diccionario base de Stop: inglés (con traducción
 * al español) y español. Idempotente: se puede correr de nuevo (actualiza traducciones,
 * no pisa palabras que la moderación ya rechazó).
 *
 *   php artisan db:seed --class=StopDictionarySeeder
 */
class StopDictionarySeeder extends Seeder
{
    /**
     * "A: ant=hormiga, ape=simio\nB: bear" → [['ant','hormiga'],['ape','simio'],['bear',null]]
     *
     * @return list<array{0: string, 1: ?string}>
     */
    public static function parse(string $block) : array
    {
        $pairs = [];
        foreach (preg_split('/\R/', trim($block)) as $line) {
            [, $list] = array_pad(explode(':', $line, 2), 2, '');
            foreach (array_filter(array_map('trim', explode(',', $list))) as $item) {
                [$word, $translation] = array_pad(explode('=', $item, 2), 2, null);
                $pairs[] = [trim($word), $translation !== null ? trim($translation) : null];
            }
        }

        return $pairs;
    }

    /** @return array{categories: int, words: int, words_es: int} */
    public function run() : array
    {
        $categories = 0;
        $words = 0;
        $wordsEs = 0;

        foreach ((array) require __DIR__ . '/data/stop_dictionary_en.php' as $slug => $def) {
            $category = StopCategory::withTrashed()->firstOrNew(['slug' => $slug]);
            $category->fill(['name' => $def['name'], 'name_es' => $def['name_es'], 'difficulty' => $def['difficulty'], 'is_active' => true]);
            $category->deleted_at = null;
            $category->save();
            $categories++;

            $words += $this->seedWords($category, 'en', $def['words']);
        }

        // Categorías que solo existen en español (apellido, comida, deporte…): se crean aquí y no tienen palabras en inglés,
        // así que una sala en inglés no las usa (ver StopRoundService::startRound).
        foreach ((array) require __DIR__ . '/data/stop_dictionary_es_categories.php' as $slug => $def) {
            $category = StopCategory::withTrashed()->firstOrNew(['slug' => $slug]);
            $category->fill(['name' => $def['name'], 'name_es' => $def['name_es'], 'difficulty' => $def['difficulty'], 'is_active' => $category->exists ? $category->is_active : true]);
            $category->deleted_at = null;
            $category->save();
            $categories++;

            $wordsEs += $this->seedWords($category, 'es', $def['words']);
        }

        // Español: mismas categorías (por slug), sin traducciones. Base curada y paquete de Venezuela/Latinoamérica.
        foreach (['stop_dictionary_es.php', 'stop_dictionary_es_ve.php'] as $file) {
            foreach ((array) require __DIR__ . '/data/' . $file as $slug => $block) {
                $category = StopCategory::where('slug', $slug)->first();
                if ($category) {
                    $wordsEs += $this->seedWords($category, 'es', $block);
                }
            }
        }

        $this->command?->info("Stop: {$categories} categorías, {$words} palabras en inglés y {$wordsEs} en español.");

        return ['categories' => $categories, 'words' => $words, 'words_es' => $wordsEs];
    }

    private function seedWords(StopCategory $category, string $locale, string $block) : int
    {
        $count = 0;
        foreach (self::parse($block) as [$word, $translation]) {
            $normalized = StopWordNormalizer::normalize($word);
            $entry = StopWord::withTrashed()->firstOrNew(['category_id' => $category->id, 'locale' => $locale, 'word' => $normalized]);
            $entry->letter = StopWordNormalizer::firstLetter($normalized);
            $entry->translation_es = $translation;
            $entry->status = $entry->exists ? $entry->status : 'approved';
            $entry->deleted_at = null;
            $entry->save();
            $count++;
        }

        return $count;
    }
}
