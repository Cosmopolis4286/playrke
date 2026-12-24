<?php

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

/** Lobby de salas públicas: listar, entrar sin código y no filtrar las privadas. */
class StopLobbyTest extends TestCase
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
    public function a_full_or_started_room_rejects_the_join() : void
    {
        $full = $this->room('Llena', players: 3, maxPlayers: 3);
        $started = $this->room('Empezada', status: 'playing', players: 1);

        $this->actingAs($this->me)->postJson(route('stop.games.join-public', $full->id))->assertStatus(409);
        $this->actingAs($this->me)->postJson(route('stop.games.join-public', $started->id))->assertStatus(409);
    }

    #[Test]
    public function a_full_room_is_still_offered_to_a_player_already_inside_it() : void
    {
        $game = $this->room('Llena', players: 3, maxPlayers: 3);
        StopPlayer::query()->where('game_id', $game->id)->firstOrFail()->update(['user_id' => $this->me->id]);

        $rooms = $this->actingAs($this->me)->getJson(route('stop.lobby'))->json('rooms');

        $this->assertCount(1, $rooms);
        $this->assertTrue($rooms[0]['mine']);
    }

    #[Test]
    public function a_host_cannot_keep_more_than_the_allowed_number_of_open_rooms() : void
    {
        config(['stop.max_open_rooms_per_host' => 2]);
        $admin = User::factory()->create();
        foreach (['uno', 'dos'] as $title) {
            $this->actingAs($admin)->postJson(route('stop.games.store'), ['title' => $title, 'categories_per_round' => 3])->assertCreated();
        }

        $this->actingAs($admin)->postJson(route('stop.games.store'), ['title' => 'tres', 'categories_per_round' => 3])
            ->assertStatus(429)->assertJson(['error_code' => 'STOP_TOO_MANY_OPEN_ROOMS']);
    }

    #[Test]
    public function a_player_can_join_a_public_room_without_the_code() : void
    {
        $game = $this->room('Abierta', players: 1);

        $this->actingAs($this->me)->postJson(route('stop.games.join-public', $game->id))->assertOk()->assertJson(['game_id' => (string) $game->id]);
        $this->assertTrue(StopPlayer::where(['game_id' => $game->id, 'user_id' => $this->me->id])->exists());
        // Idempotente.
        $this->actingAs($this->me)->postJson(route('stop.games.join-public', $game->id))->assertOk();
        $this->assertSame(2, StopPlayer::where('game_id', $game->id)->count());
    }

    #[Test]
    public function a_player_can_leave_a_waiting_room_but_the_host_cannot() : void
    {
        $game = $this->room('Sala', players: 1);
        $host = User::findOrFail(StopRoom::findOrFail($game->room_id)->host_id);
        $this->actingAs($this->me)->postJson(route('stop.games.join-public', $game->id))->assertOk();

        $this->actingAs($this->me)->postJson(route('stop.games.leave', $game->id))->assertOk();
        $this->assertFalse(StopPlayer::where(['game_id' => $game->id, 'user_id' => $this->me->id])->exists());
        $this->actingAs($this->me)->postJson(route('stop.games.leave', $game->id))->assertOk(); // idempotente
        $this->actingAs($host)->postJson(route('stop.games.leave', $game->id))->assertStatus(422)->assertJson(['error_code' => 'STOP_HOST_CANNOT_LEAVE']);
    }

    #[Test]
    public function a_private_room_cannot_be_joined_by_game_id_and_looks_like_it_does_not_exist() : void
    {
        $game = $this->room('Privada', visibility: 'private', players: 1);

        $this->actingAs($this->me)->postJson(route('stop.games.join-public', $game->id))->assertNotFound();
        $this->actingAs($this->me)->postJson(route('stop.games.join-public', '999999999'))->assertNotFound();
        $this->assertFalse(StopPlayer::where(['game_id' => $game->id, 'user_id' => $this->me->id])->exists());
    }

    #[Test]
    public function a_started_game_cannot_be_cancelled_or_left() : void
    {
        $game = $this->room('En juego', status: 'playing', players: 2);
        $host = User::findOrFail(StopRoom::findOrFail($game->room_id)->host_id);

        $this->actingAs($host)->postJson(route('stop.games.cancel', $game->id))->assertStatus(409);
        $this->assertSame('playing', $game->refresh()->status);
    }

    #[Test]
    public function cancelling_a_room_frees_the_hosts_open_room_slot() : void
    {
        config(['stop.max_open_rooms_per_host' => 1]);
        $admin = User::factory()->create();
        $id = $this->actingAs($admin)->postJson(route('stop.games.store'), ['title' => 'uno', 'categories_per_round' => 3])->assertCreated()->json('game_id');
        $this->actingAs($admin)->postJson(route('stop.games.store'), ['title' => 'dos', 'categories_per_round' => 3])->assertStatus(429);

        $this->actingAs($admin)->postJson(route('stop.games.cancel', $id))->assertOk();
        $this->actingAs($admin)->postJson(route('stop.games.store'), ['title' => 'dos', 'categories_per_round' => 3])->assertCreated();
    }

    #[Test]
    public function it_lists_only_open_public_rooms_with_room_for_more_players() : void
    {
        $open = $this->room('Abierta', players: 2);
        $this->room('Privada', visibility: 'private');
        $this->room('Empezada', status: 'playing');
        $this->room('Cancelada', status: 'cancelled');
        $this->room('Llena', players: 3, maxPlayers: 3);

        $rooms = $this->actingAs($this->me)->getJson(route('stop.lobby'))->assertOk()->json('rooms');

        $this->assertSame(['Abierta'], array_column($rooms, 'title'));
        $this->assertSame((string) $open->id, $rooms[0]['game_id']);
        $this->assertSame(2, $rooms[0]['players']);
        $this->assertFalse($rooms[0]['mine']);
        $this->assertArrayNotHasKey('code', $rooms[0]);
    }

    #[Test]
    public function only_the_host_sees_the_invite_code_in_the_game_state() : void
    {
        $game = $this->room('Privada', visibility: 'private', players: 2);
        $room = StopRoom::findOrFail($game->room_id);
        $guest = StopPlayer::where('game_id', $game->id)->where('user_id', '!=', $room->host_id)->firstOrFail();

        $host = $this->actingAs(User::findOrFail($room->host_id))->getJson(route('stop.games.show', $game->id))->json('room');
        $other = $this->actingAs(User::findOrFail($guest->user_id))->getJson(route('stop.games.show', $game->id))->json('room');

        $this->assertTrue($host['is_host']);
        $this->assertSame($room->code, $host['code']);
        $this->assertFalse($other['is_host']);
        $this->assertNull($other['code']);
    }

    #[Test]
    public function rooms_past_their_waiting_time_are_not_offered_even_before_the_sweep_cancels_them() : void
    {
        config(['stop.waiting_ttl_minutes' => 60]);
        $old = $this->room('Vieja');
        StopGame::query()->whereKey($old->id)->update(['created_at' => now()->subMinutes(61)]);
        $this->room('Reciente');

        $this->assertSame(['Reciente'], array_column($this->actingAs($this->me)->getJson(route('stop.lobby'))->json('rooms'), 'title'));
    }

    #[Test]
    public function the_entry_page_ships_the_open_rooms_and_the_lobby_requires_login() : void
    {
        $this->room('Abierta', players: 1);

        $this->actingAs($this->me)->get(route('stop.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Games/Stop/Index')->has('rooms', 1)->where('rooms.0.title', 'Abierta'));

        auth()->logout();
        $this->getJson(route('stop.lobby'))->assertUnauthorized();
    }

    #[Test]
    public function the_host_can_cancel_a_waiting_room_and_it_leaves_the_lobby() : void
    {
        $game = $this->room('Mia', players: 1);
        $room = StopRoom::findOrFail($game->room_id);
        $host = User::findOrFail($room->host_id);

        $this->actingAs($this->me)->postJson(route('stop.games.cancel', $game->id))->assertForbidden();
        $this->actingAs($host)->postJson(route('stop.games.cancel', $game->id))->assertOk();

        $this->assertSame('cancelled', $game->refresh()->status);
        $this->assertSame('cancelled', $room->refresh()->status);
        $this->assertSame([], $this->actingAs($this->me)->getJson(route('stop.lobby'))->json('rooms'));
        $this->actingAs($host)->postJson(route('stop.games.cancel', $game->id))->assertStatus(409);
    }

    #[Test]
    public function the_list_can_be_filtered_by_language_and_ignores_unknown_languages() : void
    {
        $this->room('English room', locale: 'en');
        $this->room('Sala en español', locale: 'es');

        $this->assertSame(['Sala en español'], array_column($this->actingAs($this->me)->getJson(route('stop.lobby', ['locale' => 'es']))->json('rooms'), 'title'));
        $this->assertCount(2, $this->actingAs($this->me)->getJson(route('stop.lobby', ['locale' => 'xx']))->json('rooms'));
    }

    #[Test]
    public function the_lobby_shows_the_host_username_never_their_real_name() : void
    {
        $host = User::factory()->create(['first_name' => 'Nombre', 'last_name' => 'Apellidoreal', 'username' => 'el_anfi']);
        $game = $this->room('Abierta');
        StopRoom::findOrFail($game->room_id)->update(['host_id' => $host->id]);

        $json = $this->actingAs($this->me)->getJson(route('stop.lobby'))->assertOk()->json('rooms');

        $this->assertSame('el_anfi', $json[0]['host']);
        $this->assertStringNotContainsString('Apellidoreal', json_encode($json));
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function room(string $title, string $visibility = 'public', string $status = 'waiting', string $locale = 'en', int $players = 1, int $maxPlayers = 20) : StopGame
    {
        $host = User::factory()->create();
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => $title, 'host_id' => $host->id, 'locale' => $locale, 'visibility' => $visibility,
            'status' => $status, 'max_players' => $maxPlayers, 'rounds_count' => 3, 'categories_per_round' => 3, 'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
        $game = StopGame::create(['room_id' => $room->id, 'status' => $status]);
        StopPlayer::create(['game_id' => $game->id, 'user_id' => $host->id]);
        for ($i = 1; $i < $players; $i++) {
            StopPlayer::create(['game_id' => $game->id, 'user_id' => User::factory()->create()->id]);
        }

        return $game;
    }
}
