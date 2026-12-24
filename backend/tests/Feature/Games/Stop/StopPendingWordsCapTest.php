<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopWord;
use App\Domains\Games\Stop\Services\StopWordModerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Topes contra el relleno de la cola de moderación con palabras desconocidas. */
class StopPendingWordsCapTest extends TestCase
{
    use RefreshDatabase;

    private string $category;

    protected function setUp() : void
    {
        parent::setUp();
        config(['stop.moderation.max_new_words_per_round' => 3, 'stop.moderation.max_pending_words' => 5]);
        $this->category = (string) StopCategory::create(['name' => 'Animal', 'slug' => 'animal-' . Str::random(4)])->id;
    }

    #[Test]
    public function a_round_registers_at_most_the_allowed_number_of_new_words() : void
    {
        $registered = $this->register(['aaa', 'aab', 'aac', 'aad', 'aae']);

        $this->assertSame(3, $registered);
        $this->assertSame(3, StopWord::where('status', 'pending')->count());
    }

    #[Test]
    public function junk_that_does_not_look_like_a_word_is_never_queued() : void
    {
        $registered = $this->register(['a', 'abc123', 'www site com net', str_repeat('a', 41), 'ab_cd', '', 'perro', 'ice cream', 'ab-cd']);

        $this->assertSame(3, $registered); // perro, ice cream, ab-cd (el resto se descarta)
        $this->assertEqualsCanonicalizing(['perro', 'ice cream', 'ab-cd'], StopWord::pluck('word')->all());
    }

    #[Test]
    public function repeating_the_same_word_in_one_round_counts_once() : void
    {
        $this->assertSame(1, $this->register(['perro', 'perro', 'perro']));
    }

    #[Test]
    public function the_total_of_pending_words_per_language_is_capped() : void
    {
        $this->register(['aaa', 'aab', 'aac']);
        $this->register(['bba', 'bbb', 'bbc']);

        $this->assertSame(5, StopWord::where(['locale' => 'en', 'status' => 'pending'])->count());
        // Otro idioma tiene su propio cupo.
        $this->assertSame(3, $this->register(['ccc', 'ccd', 'cce', 'ccf'], 'es'));
    }

    #[Test]
    public function words_already_in_the_queue_do_not_use_up_the_round_budget() : void
    {
        $this->register(['aaa', 'aab']);

        // 'aaa' y 'aab' ya existen: las 3 nuevas caben aunque la ronda traiga 5 desconocidas.
        $this->assertSame(1, $this->register(['aaa', 'aab', 'aac']));
        $this->assertSame(3, StopWord::where('status', 'pending')->count());
    }

    /** @param list<string> $words */
    private function register(array $words, string $locale = 'en') : int
    {
        return app(StopWordModerationService::class)->registerUnknownBatch(
            $locale,
            array_map(fn (string $w) => ['category_id' => $this->category, 'normalized' => $w], $words),
        );
    }
}
