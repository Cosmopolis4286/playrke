<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopWord;
use App\Domains\Games\Stop\Services\StopGameService;
use App\Domains\Games\Stop\Services\StopRoundService;
use App\Http\Middleware\RoleMiddleware;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** El lobby se comparte unos segundos entre quienes lo miran, y la cobertura de letras del diccionario se calcula una vez cada pocos minutos. */
class StopLobbyAndLettersCacheTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp() : void
    {
        parent::setUp();
        config(['stop.enabled' => true, 'stop.locales' => ['en', 'es']]);
        $this->withoutMiddleware(RoleMiddleware::class);
        Cache::flush();
    }

    #[Test]
    public function a_player_inside_a_waiting_room_never_gets_the_shared_list_and_still_sees_their_full_room() : void
    {
        config(['stop.lobby.cache_seconds' => 3]);
        $this->room('Abierta');
        $full = $this->room('Llena', players: 2, maxPlayers: 2);
        $me = User::factory()->create();
        StopPlayer::query()->where('game_id', $full->id)->firstOrFail()->update(['user_id' => $me->id]);

        // Alguien de fuera llena la caché común: la sala llena no está en ella.
        $outsider = $this->actingAs(User::factory()->create())->getJson(route('stop.lobby'))->json('rooms');
        $this->assertSame(['Abierta'], array_column($outsider, 'title'));

        $mine = $this->actingAs($me)->getJson(route('stop.lobby'))->json('rooms');
        $this->assertSame(['Llena', 'Abierta'], array_column($mine, 'title'));
        $this->assertTrue($mine[0]['mine']);
        $this->assertFalse($mine[1]['mine']);
    }

    #[Test]
    public function different_filters_and_pages_do_not_share_an_entry() : void
    {
        config(['stop.lobby.cache_seconds' => 3]);
        $this->room('Frutas');
        $this->room('Animales');
        $viewer = User::factory()->create();

        $this->assertSame(['Frutas'], array_column($this->actingAs($viewer)->getJson(route('stop.lobby', ['q' => 'frut']))->json('rooms'), 'title'));
        $this->assertSame(['Animales'], array_column($this->actingAs($viewer)->getJson(route('stop.lobby', ['q' => 'anim']))->json('rooms'), 'title'));
        $this->assertCount(1, $this->actingAs($viewer)->getJson(route('stop.lobby', ['per_page' => 1]))->json('rooms'));
        $this->assertCount(2, $this->actingAs($viewer)->getJson(route('stop.lobby'))->json('rooms'));
    }

    #[Test]
    public function the_cached_list_serves_few_queries_to_the_next_viewer() : void
    {
        config(['stop.lobby.cache_seconds' => 3]);
        foreach (range(1, 5) as $i) {
            $this->room("Sala {$i}");
        }
        $this->actingAs(User::factory()->create())->getJson(route('stop.lobby'))->assertOk();
        $viewer = User::factory()->create();

        DB::connection()->enableQueryLog();
        $this->actingAs($viewer)->getJson(route('stop.lobby'))->assertOk();
        $queries = array_filter(DB::connection()->getQueryLog(), fn (array $q) => str_contains($q['query'], 'stop_'));

        $this->assertLessThanOrEqual(1, count($queries), 'solo la comprobación de si está dentro de una sala');
    }

    #[Test]
    public function the_letter_coverage_is_computed_once_and_reused_by_the_next_rounds() : void
    {
        config(['stop.letters_cache_seconds' => 600, 'stop.min_words_per_letter' => 2]);
        $ids = [];
        foreach (['Uno', 'Dos', 'Tres'] as $name) {
            $ids[] = StopCategory::create(['name' => $name, 'slug' => Str::slug($name) . '-' . Str::random(4)])->id;
        }
        foreach ($ids as $id) {
            foreach (['mesa', 'mono'] as $word) {
                StopWord::create(['category_id' => $id, 'locale' => 'en', 'letter' => 'M', 'word' => $word, 'status' => 'approved']);
            }
        }
        $game = $this->playingGame('en');
        $rounds = app(StopRoundService::class);

        DB::connection()->enableQueryLog();
        $first = $rounds->startRound($game);
        $firstCount = $this->wordQueries();
        DB::connection()->flushQueryLog();
        $game->update(['current_round' => 0]);
        $second = $rounds->startRound($game->refresh());

        $this->assertSame(1, $firstCount, 'la primera ronda consulta el diccionario una vez');
        $this->assertSame(0, $this->wordQueries(), 'la siguiente reutiliza la cobertura guardada');
        $this->assertSame('M', $first->letter, 'la única letra con cobertura suficiente');
        $this->assertSame(2, $second->number);
    }

    #[Test]
    public function viewers_outside_any_room_share_the_cached_list_for_a_few_seconds() : void
    {
        config(['stop.lobby.cache_seconds' => 3]);
        $this->room('Primera');
        $a = User::factory()->create();
        $b = User::factory()->create();

        $first = $this->actingAs($a)->getJson(route('stop.lobby'))->assertOk()->json();
        $this->room('Segunda');

        // Otro espectador, un instante después: la misma lista, sin consultar otra vez.
        $second = $this->actingAs($b)->getJson(route('stop.lobby'))->assertOk()->json();

        $this->assertSame(['Primera'], array_column($first['rooms'], 'title'));
        $this->assertSame($first['rooms'], $second['rooms']);
        $this->assertSame(1, $second['meta']['total']);
        $this->assertFalse($second['rooms'][0]['mine']);

        Cache::flush(); // vence la caché: aparece la sala nueva
        $this->assertSame(['Segunda', 'Primera'], array_column($this->actingAs($b)->getJson(route('stop.lobby'))->json('rooms'), 'title'));
    }

    #[Test]
    public function with_the_cache_off_each_round_reads_the_dictionary() : void
    {
        config(['stop.letters_cache_seconds' => 0]);
        foreach (['Uno', 'Dos', 'Tres'] as $name) {
            StopCategory::create(['name' => $name, 'slug' => Str::slug($name) . '-' . Str::random(4)]);
        }
        $game = $this->playingGame('en');

        DB::connection()->enableQueryLog();
        app(StopRoundService::class)->startRound($game);

        $this->assertSame(1, $this->wordQueries());
    }

    private function playingGame(string $locale) : StopGame
    {
        $host = User::factory()->create();
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => 'Cobertura', 'host_id' => $host->id, 'locale' => $locale,
            'max_players' => 10, 'rounds_count' => 18, 'categories_per_round' => 3, 'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
        $games = app(StopGameService::class);
        $game = $games->createGame($room);
        $games->join($game, (string) $host->id);
        $games->join($game, (string) User::factory()->create()->id);
        $game->update(['status' => 'playing']);

        return $game->refresh();
    }

    private function room(string $title, int $players = 1, int $maxPlayers = 20) : StopGame
    {
        $host = User::factory()->create();
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => $title, 'host_id' => $host->id, 'locale' => 'en', 'visibility' => 'public',
            'status' => 'waiting', 'max_players' => $maxPlayers, 'rounds_count' => 3, 'categories_per_round' => 3, 'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
        $game = StopGame::create(['room_id' => $room->id, 'status' => 'waiting']);
        StopPlayer::create(['game_id' => $game->id, 'user_id' => $host->id]);
        for ($i = 1; $i < $players; $i++) {
            StopPlayer::create(['game_id' => $game->id, 'user_id' => User::factory()->create()->id]);
        }

        return $game;
    }

    private function wordQueries() : int
    {
        return count(array_filter(DB::connection()->getQueryLog(), fn (array $q) => str_contains($q['query'], 'stop_words') && str_contains(strtolower($q['query']), 'group by')));
    }
}
