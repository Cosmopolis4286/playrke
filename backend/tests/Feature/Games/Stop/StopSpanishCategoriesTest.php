<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopWord;
use App\Domains\Games\Stop\Services\StopGameService;
use App\Domains\Games\Stop\Services\StopRoundService;
use App\Models\User;
use Database\Seeders\StopDictionarySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Las categorías que solo existen en español (apellido, comida, deporte, marca, verbo…). */
class StopSpanishCategoriesTest extends TestCase
{
    use RefreshDatabase;

    private const NEW = ['surname', 'food', 'sport', 'brand', 'verb', 'body', 'clothing', 'drink', 'instrument'];

    #[Test]
    public function a_moderator_who_deactivated_one_keeps_it_deactivated_after_reseeding() : void
    {
        (new StopDictionarySeeder)->run();
        StopCategory::where('slug', 'brand')->update(['is_active' => false]);

        (new StopDictionarySeeder)->run();

        $this->assertFalse((bool) StopCategory::where('slug', 'brand')->value('is_active'));
    }

    #[Test]
    public function english_rooms_never_get_them_and_spanish_rooms_do() : void
    {
        config(['stop.enabled' => true, 'stop.locales' => ['en', 'es'], 'stop.letters_cache_seconds' => 0]);
        Queue::fake();
        (new StopDictionarySeeder)->run();
        $newIds = StopCategory::whereIn('slug', self::NEW)->pluck('id')->map(fn ($i) => (string) $i)->all();

        $seen = ['en' => [], 'es' => []];
        foreach (['en', 'es'] as $locale) {
            for ($i = 0; $i < 25; $i++) {
                $round = $this->startRound($locale);
                $seen[$locale] = array_merge($seen[$locale], array_map('strval', $round->category_ids));
            }
        }

        $this->assertSame([], array_intersect($seen['en'], $newIds), 'una sala en inglés no usa categorías sin palabras en inglés');
        $this->assertNotEmpty(array_intersect($seen['es'], $newIds), 'una sala en español sí las usa');
    }

    #[Test]
    public function the_seeder_creates_them_with_spanish_words_only_and_is_idempotent() : void
    {
        (new StopDictionarySeeder)->run();
        $words = StopWord::count();
        (new StopDictionarySeeder)->run();
        $this->assertSame($words, StopWord::count());

        foreach (self::NEW as $slug) {
            $category = StopCategory::where('slug', $slug)->firstOrFail();
            $this->assertTrue((bool) $category->is_active, $slug);
            $this->assertSame(0, StopWord::where(['category_id' => $category->id, 'locale' => 'en'])->count(), "{$slug} no tiene palabras en inglés");
            $this->assertGreaterThan(40, StopWord::where(['category_id' => $category->id, 'locale' => 'es'])->count(), "{$slug} con pocas palabras");
        }
        $this->assertSame('Apellido', StopCategory::where('slug', 'surname')->value('name_es'));
        $this->assertSame(1, StopWord::where(['locale' => 'es', 'word' => 'rodriguez', 'category_id' => StopCategory::where('slug', 'surname')->value('id')])->count(), 'sin tildes ni mayúsculas');
    }

    private function startRound(string $locale) : \App\Domains\Games\Stop\Models\StopRound
    {
        $host = User::factory()->create();
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => 'Sala', 'host_id' => $host->id, 'locale' => $locale, 'max_players' => 4,
            'rounds_count' => 3, 'categories_per_round' => 5, 'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
        $games = app(StopGameService::class);
        $game = $games->createGame($room);
        $games->join($game, (string) $host->id);
        $game->update(['status' => 'playing']);

        return app(StopRoundService::class)->startRound(StopGame::findOrFail($game->id));
    }
}
