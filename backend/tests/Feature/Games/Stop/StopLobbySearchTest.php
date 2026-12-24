<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Http\Middleware\RoleMiddleware;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Lobby de Stop con búsqueda y paginación: salas públicas, sin filtrar privadas ni llenas, con total real. */
class StopLobbySearchTest extends TestCase
{
    use RefreshDatabase;

    private User $me;

    protected function setUp() : void
    {
        parent::setUp();
        config(['stop.enabled' => true, 'stop.locales' => ['en', 'es']]);
        $this->withoutMiddleware(RoleMiddleware::class);
        $this->me = User::factory()->create();
    }

    #[Test]
    public function a_full_room_still_shows_to_a_player_inside_it() : void
    {
        $game = $this->room('Llena frutas', players: 2, maxPlayers: 2);
        StopPlayer::query()->where('game_id', $game->id)->firstOrFail()->update(['user_id' => $this->me->id]);

        $result = $this->lobby(['q' => 'frutas']);

        $this->assertSame(['Llena frutas'], array_column($result['rooms'], 'title'));
        $this->assertTrue($result['rooms'][0]['mine']);
    }

    #[Test]
    public function it_paginates_newest_first_with_a_real_total() : void
    {
        foreach (range(1, 5) as $i) {
            $this->room("Sala {$i}");
        }

        $first = $this->lobby(['per_page' => 2]);
        $this->assertSame(['Sala 5', 'Sala 4'], array_column($first['rooms'], 'title'));
        $this->assertSame(['page' => 1, 'per_page' => 2, 'total' => 5, 'last_page' => 3], $first['meta']);

        $this->assertSame(['Sala 3', 'Sala 2'], array_column($this->lobby(['per_page' => 2, 'page' => 2])['rooms'], 'title'));
        $this->assertSame(['Sala 1'], array_column($this->lobby(['per_page' => 2, 'page' => 3])['rooms'], 'title'));

        // Una página que ya no existe (las salas empezaron) devuelve la última, no una lista en blanco.
        $beyond = $this->lobby(['per_page' => 2, 'page' => 99]);
        $this->assertSame(3, $beyond['meta']['page']);
        $this->assertSame(['Sala 1'], array_column($beyond['rooms'], 'title'));
    }

    #[Test]
    public function it_searches_by_title_and_by_host_username_ignoring_case() : void
    {
        $this->room('Frutas y verduras');
        $this->room('Capitales', host: User::factory()->create(['username' => 'maria_stop']));
        $this->room('Otra');

        $this->assertSame(['Frutas y verduras'], array_column($this->lobby(['q' => 'VERDU'])['rooms'], 'title'));
        $this->assertSame(['Capitales'], array_column($this->lobby(['q' => 'maria'])['rooms'], 'title'));
        $this->assertSame(1, $this->lobby(['q' => 'maria'])['meta']['total']);
        $this->assertSame([], $this->lobby(['q' => 'no existe'])['rooms']);
    }

    #[Test]
    public function private_full_and_stale_rooms_never_show_up_in_a_search_or_in_the_total() : void
    {
        $this->room('Secreta frutas', visibility: 'private');
        $this->room('Llena frutas', players: 3, maxPlayers: 3);
        $this->room('Abierta frutas');

        $result = $this->lobby(['q' => 'frutas']);

        $this->assertSame(['Abierta frutas'], array_column($result['rooms'], 'title'));
        $this->assertSame(1, $result['meta']['total']);
    }

    #[Test]
    public function search_wildcards_are_literal_text() : void
    {
        $this->room('100% frutas');
        $this->room('Otra sala');

        // Sin escapar, "%" y "_" coincidirían con cualquier cosa.
        $this->assertSame(['100% frutas'], array_column($this->lobby(['q' => '100%'])['rooms'], 'title'));
        $this->assertSame([], $this->lobby(['q' => '_'])['rooms']);
        $this->assertSame([], $this->lobby(['q' => '%'])['rooms'] === [] ? [] : array_diff(array_column($this->lobby(['q' => '%'])['rooms'], 'title'), ['100% frutas']));
    }

    #[Test]
    public function the_filters_combine_and_the_inputs_are_validated() : void
    {
        $this->room('Frutas', locale: 'es');
        $this->room('Frutas', locale: 'en');

        $this->assertCount(1, $this->lobby(['q' => 'frutas', 'locale' => 'es'])['rooms']);
        $this->assertCount(2, $this->lobby(['q' => 'frutas'])['rooms']);

        foreach ([['page' => 0], ['per_page' => 0], ['per_page' => 31], ['q' => str_repeat('a', 41)], ['page' => 'x']] as $bad) {
            $this->actingAs($this->me)->getJson(route('stop.lobby', $bad))->assertStatus(422);
        }
    }

    #[Test]
    public function the_lobby_endpoint_is_rate_limited_per_player() : void
    {
        for ($i = 0; $i < 90; $i++) {
            $code = $this->actingAs($this->me)->getJson(route('stop.lobby'))->getStatusCode();
            $this->assertNotSame(429, $code, "429 en la petición {$i}");
        }

        $this->actingAs($this->me)->getJson(route('stop.lobby'))->assertStatus(429);
    }

    #[Test]
    public function the_page_gets_the_first_page_and_its_totals() : void
    {
        foreach (range(1, 14) as $i) {
            $this->room("Sala {$i}");
        }

        $this->actingAs($this->me)->get(route('stop.index'))->assertInertia(fn ($page) => $page->component('Games/Stop/Index')
            ->has('rooms', 12)->where('lobbyMeta.total', 14)->where('lobbyMeta.last_page', 2)->where('rooms.0.title', 'Sala 14'));
    }

    /** @return array{rooms: list<array<string, mixed>>, meta: array<string, int>} */
    private function lobby(array $query = []) : array
    {
        return $this->actingAs($this->me)->getJson(route('stop.lobby', $query))->assertOk()->json();
    }

    private function room(string $title, string $visibility = 'public', string $locale = 'en', int $players = 1, int $maxPlayers = 20, ?User $host = null) : StopGame
    {
        $host ??= User::factory()->create();
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => $title, 'host_id' => $host->id, 'locale' => $locale, 'visibility' => $visibility,
            'status' => 'waiting', 'max_players' => $maxPlayers, 'rounds_count' => 3, 'categories_per_round' => 3, 'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
        $game = StopGame::create(['room_id' => $room->id, 'status' => 'waiting']);
        StopPlayer::create(['game_id' => $game->id, 'user_id' => $host->id]);
        for ($i = 1; $i < $players; $i++) {
            StopPlayer::create(['game_id' => $game->id, 'user_id' => User::factory()->create()->id]);
        }

        return $game;
    }
}
