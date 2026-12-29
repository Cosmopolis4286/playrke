<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Services\StopRematchService;
use App\Domains\Games\Stop\Services\StopRoundService;
use App\Models\User;
use Database\Seeders\StopDictionarySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\MakesStopStaff;
use Tests\TestCase;

/** El anfitrión elige con qué categorías se juega su sala. */
class StopCategorySelectionTest extends TestCase
{
    use MakesStopStaff;
    use RefreshDatabase;

    private User $host;

    protected function setUp() : void
    {
        parent::setUp();
        config(['stop.enabled' => true, 'stop.locales' => ['en', 'es'], 'stop.letters_cache_seconds' => 0]);
        Queue::fake();
        (new StopDictionarySeeder)->run();
        $this->host = $this->stopStaff(User::factory()->create());
    }

    #[Test]
    public function an_invalid_selection_is_rejected() : void
    {
        $post = fn (array $slugs, string $locale = 'es') => $this->actingAs($this->host)->postJson(route('stop.games.store'), ['title' => 'S', 'locale' => $locale, 'category_slugs' => $slugs]);

        $post(['animal', 'food'])->assertStatus(422)->assertJson(['error_code' => 'STOP_INVALID_CATEGORY_SELECTION']); // menos de las que se juegan por ronda
        $post(['animal', 'food', 'sport', 'verb', 'drink', 'nope'])->assertStatus(422)->assertJson(['error_code' => 'STOP_INVALID_CATEGORY_SELECTION']);
        // Una sala en inglés no acepta categorías que solo existen en español.
        $post(['animal', 'food', 'sport', 'verb', 'drink', 'clothing'], 'en')->assertStatus(422)->assertJson(['error_code' => 'STOP_INVALID_CATEGORY_SELECTION']);
        $this->assertSame(0, StopRoom::count());
    }

    #[Test]
    public function the_index_offers_each_language_only_its_own_categories() : void
    {
        $props = $this->actingAs($this->host)->get(route('stop.index'))->assertOk()->viewData('page')['props']['categoriesByLocale'];

        $en = array_column($props['en'], 'slug');
        $es = array_column($props['es'], 'slug');
        $this->assertContains('animal', $en);
        $this->assertNotContains('surname', $en);
        $this->assertContains('surname', $es);
        $this->assertContains('animal', $es);
    }

    #[Test]
    public function the_room_only_plays_the_chosen_categories_and_a_rematch_keeps_them() : void
    {
        $slugs = ['animal', 'food', 'sport', 'verb', 'drink', 'clothing'];
        $gameId = $this->actingAs($this->host)->postJson(route('stop.games.store'), [
            'title' => 'Mi sala', 'locale' => 'es', 'category_slugs' => $slugs,
        ])->assertCreated()->json('game_id');

        $room = StopRoom::query()->findOrFail(StopGame::query()->findOrFail($gameId)->room_id);
        $expected = StopCategory::whereIn('slug', $slugs)->pluck('id')->map(fn ($i) => (string) $i)->sort()->values()->all();
        $this->assertSame($expected, collect($room->category_ids)->map(fn ($i) => (string) $i)->sort()->values()->all());

        $game = StopGame::query()->findOrFail($gameId);
        $game->update(['status' => 'playing']);
        $round = app(StopRoundService::class)->startRound($game);
        $this->assertEqualsCanonicalizing($expected, array_map('strval', $round->category_ids), 'con 6 elegidas y 6 por ronda salen exactamente esas');

        $game->update(['status' => 'finished']);
        $new = app(StopRematchService::class)->create($game->refresh(), (string) $this->host->id);
        $this->assertEqualsCanonicalizing($expected, array_map('strval', StopRoom::query()->findOrFail($new->room_id)->category_ids));
    }

    #[Test]
    public function without_a_selection_all_categories_are_drawn_as_before() : void
    {
        $gameId = $this->actingAs($this->host)->postJson(route('stop.games.store'), ['title' => 'Sala', 'locale' => 'es'])->assertCreated()->json('game_id');

        $this->assertNull(StopRoom::query()->findOrFail(StopGame::query()->findOrFail($gameId)->room_id)->category_ids);
    }
}
