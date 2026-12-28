<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopWord;
use Database\Seeders\StopDictionarySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StopDictionarySeederTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function every_classic_letter_has_words_in_most_categories() : void
    {
        (new StopDictionarySeeder)->run();

        foreach ((array) config('stop.letters.en.classic') as $letter) {
            $this->assertGreaterThanOrEqual(5, StopWord::where('locale', 'en')->where('letter', $letter)->distinct()->count('category_id'), "Letra {$letter} con pocas categorías");
        }
    }

    #[Test]
    public function every_classic_spanish_letter_has_words_in_most_categories() : void
    {
        (new StopDictionarySeeder)->run();

        foreach ((array) config('stop.letters.es.classic') as $letter) {
            $this->assertGreaterThanOrEqual(5, StopWord::where('locale', 'es')->where('letter', $letter)->distinct()->count('category_id'), "Letra {$letter} (es) con pocas categorías");
        }
    }

    #[Test]
    public function it_seeds_the_spanish_dictionary_with_its_own_enye_and_accent_free_forms() : void
    {
        $result = (new StopDictionarySeeder)->run();
        $this->assertGreaterThan(400, $result['words_es']);

        // Regionalismos y nombres del paquete de Venezuela: sin ellos un jugador pierde el punto por escribir «lechosa».
        foreach (['fruit' => 'lechosa', 'color' => 'rosado', 'city' => 'barquisimeto', 'name' => 'valentina', 'object' => 'chinchorro'] as $slug => $word) {
            $category = StopCategory::where('slug', $slug)->value('id');
            $this->assertSame('approved', StopWord::where(['category_id' => $category, 'locale' => 'es', 'word' => $word])->value('status'), "{$word} ({$slug})");
        }

        $animal = StopCategory::where('slug', 'animal')->value('id');
        $this->assertSame('Ñ', StopWord::where(['category_id' => $animal, 'locale' => 'es', 'word' => 'ñandu'])->value('letter'));
        $this->assertSame('H', StopWord::where(['category_id' => $animal, 'locale' => 'es', 'word' => 'hormiga'])->value('letter'));
        // Misma palabra, idiomas distintos: no chocan.
        $this->assertSame(0, StopWord::where(['locale' => 'es', 'word' => 'ant'])->count());
        $this->assertSame(1, StopWord::where(['category_id' => $animal, 'locale' => 'en', 'word' => 'ant'])->count());
    }

    #[Test]
    public function it_seeds_translated_words_and_is_idempotent() : void
    {
        $first = (new StopDictionarySeeder)->run();
        $categories = StopCategory::count();
        $words = StopWord::count();

        (new StopDictionarySeeder)->run();

        $this->assertSame($categories, StopCategory::count());
        $this->assertSame($words, StopWord::count());
        $this->assertSame($first['categories'], $categories);
        $this->assertGreaterThanOrEqual(8, $categories);
        $this->assertGreaterThan(400, $words);

        $ant = StopWord::where('word', 'ant')->firstOrFail();
        $this->assertSame('A', $ant->letter);
        $this->assertSame('hormiga', $ant->translation_es);
        $this->assertSame('País', StopCategory::where('slug', 'country')->value('name_es'));
    }

    #[Test]
    public function reseeding_does_not_resurrect_a_word_moderation_rejected() : void
    {
        (new StopDictionarySeeder)->run();
        StopWord::where('word', 'ant')->update(['status' => 'rejected']);

        (new StopDictionarySeeder)->run();

        $this->assertSame('rejected', StopWord::where('word', 'ant')->value('status'));
    }

    #[Test]
    public function the_block_format_is_parsed_with_and_without_translation() : void
    {
        $this->assertSame(
            [['ant', 'hormiga'], ['ape', 'simio'], ['bear', null]],
            StopDictionarySeeder::parse("A: ant=hormiga, ape=simio\nB: bear"),
        );
    }
}
