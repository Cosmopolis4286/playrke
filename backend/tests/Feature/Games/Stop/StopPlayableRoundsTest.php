<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopWord;
use App\Domains\Games\Stop\Services\StopGameService;
use App\Domains\Games\Stop\Services\StopRoundService;
use App\Models\User;
use Database\Seeders\StopDictionarySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Letra y categorías se eligen juntas: ninguna ronda sale sin palabras posibles. */
class StopPlayableRoundsTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function locales() : array
    {
        return ['english' => ['en'], 'spanish' => ['es']];
    }

    #[Test]
    public function an_empty_dictionary_still_plays_with_a_free_draw() : void
    {
        foreach (['Uno', 'Dos', 'Tres'] as $name) {
            StopCategory::create(['name' => $name, 'slug' => Str::slug($name) . '-' . Str::random(4)]);
        }

        $round = app(StopRoundService::class)->startRound($this->playingGame('en', categoriesPerRound: 3));

        $this->assertCount(3, $round->category_ids);
        $this->assertNotSame('', $round->letter);
    }

    #[Test]
    #[DataProvider('locales')]
    public function every_round_of_the_seeded_dictionary_has_enough_words_for_its_letter(string $locale) : void
    {
        (new StopDictionarySeeder)->run();
        $game = $this->playingGame($locale, categoriesPerRound: 4);
        $rounds = app(StopRoundService::class);

        for ($i = 0; $i < 18; $i++) {
            $round = $rounds->startRound($game);
            foreach ($round->category_ids as $categoryId) {
                $count = StopWord::where(['locale' => $locale, 'category_id' => $categoryId, 'letter' => $round->letter, 'status' => 'approved'])->count();
                $this->assertGreaterThanOrEqual(2, $count, "Ronda {$round->number}: letra {$round->letter} sin palabras en una categoría ({$locale})");
            }
        }
    }

    #[Test]
    public function only_letters_with_enough_coverage_are_drawn() : void
    {
        $ids = [];
        foreach (['Uno', 'Dos', 'Tres'] as $name) {
            $ids[] = StopCategory::create(['name' => $name, 'slug' => Str::slug($name) . '-' . Str::random(4)])->id;
        }
        foreach ($ids as $id) {
            foreach (['quesadilla', 'quimera'] as $word) {
                StopWord::create(['category_id' => $id, 'locale' => 'en', 'letter' => 'Q', 'word' => $word, 'status' => 'approved']);
            }
        }
        // La B solo cubre una categoría: no alcanza para una ronda de 3.
        foreach (['banana', 'bread'] as $word) {
            StopWord::create(['category_id' => $ids[0], 'locale' => 'en', 'letter' => 'B', 'word' => $word, 'status' => 'approved']);
        }
        config(['stop.letters.en.classic' => ['B', 'Q'], 'stop.letters.en.hard' => []]);

        $round = app(StopRoundService::class)->startRound($this->playingGame('en', categoriesPerRound: 3));

        $this->assertSame('Q', $round->letter);
    }

    private function playingGame(string $locale, int $categoriesPerRound)
    {
        $host = User::factory()->create();
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => 'Cobertura', 'host_id' => $host->id, 'locale' => $locale,
            'max_players' => 10, 'rounds_count' => 18, 'categories_per_round' => $categoriesPerRound, 'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
        $games = app(StopGameService::class);
        $game = $games->createGame($room);
        $games->join($game, (string) $host->id);
        $games->join($game, (string) User::factory()->create()->id);
        $game->update(['status' => 'playing']);

        return $game->refresh();
    }
}
