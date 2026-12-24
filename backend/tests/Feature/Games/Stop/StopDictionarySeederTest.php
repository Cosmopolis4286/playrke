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
