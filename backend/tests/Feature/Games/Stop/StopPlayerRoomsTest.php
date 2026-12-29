<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopInvitation;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\MakesStopStaff;
use Tests\TestCase;

/** Salas creadas por jugadores: solo privadas, con límites contra el abuso. El personal sigue como antes. */
class StopPlayerRoomsTest extends TestCase
{
    use MakesStopStaff;
    use RefreshDatabase;

    private User $player;

    protected function setUp() : void
    {
        parent::setUp();
        config(['stop.enabled' => true, 'stop.locales' => ['en', 'es'], 'stop.blocked_words' => []]);
        Queue::fake();
        $this->player = $this->veteran();
    }

    #[Test]
    public function a_player_can_create_only_a_private_room_with_capped_players_and_a_clean_title() : void
    {
        $response = $this->actingAs($this->player)->postJson(route('stop.games.store'), [
            'title' => "  <b>Los   panas</b> \n de Stop ", 'visibility' => 'public', 'max_players' => 50, 'categories_per_round' => 3,
        ])->assertCreated();

        $room = StopRoom::query()->where('code', $response->json('code'))->firstOrFail();
        $this->assertSame('private', $room->visibility, 'pidió pública y la sala es privada');
        $this->assertSame(12, $room->max_players);
        $this->assertSame('Los panas de Stop', $room->title);
        $this->assertTrue(StopPlayer::query()->where('game_id', $response->json('game_id'))->where('user_id', $this->player->id)->exists(), 'el anfitrión entra solo');

        $this->assertSame([], $this->actingAs($this->veteran())->getJson(route('stop.lobby'))->json('rooms'), 'no sale en el lobby público');
        $this->actingAs($this->veteran())->postJson(route('stop.games.join'), ['code' => $room->code])->assertOk();
    }

    #[Test]
    public function a_player_cannot_reinvite_someone_who_declined_even_from_another_room_nor_exceed_the_daily_invitations() : void
    {
        $guest = User::factory()->create(['username' => 'invitada']);
        $first = $this->room($this->player);
        $this->actingAs($this->player)->postJson(route('stop.invitations.store', $first->id), ['username' => 'invitada'])->assertOk();
        $this->actingAs($guest)->postJson(route('stop.invitations.decline', StopInvitation::query()->value('id')))->assertOk();

        $second = $this->room($this->player);
        $this->actingAs($this->player)->postJson(route('stop.invitations.store', $second->id), ['username' => 'invitada'])
            ->assertStatus(409)->assertJson(['error_code' => 'STOP_INVITATION_DECLINED']);

        config(['stop.player_rooms.max_invitations_per_day' => 2]);
        User::factory()->create(['username' => 'otro1']);
        User::factory()->create(['username' => 'otro2']);
        $this->actingAs($this->player)->postJson(route('stop.invitations.store', $second->id), ['username' => 'otro1'])->assertOk();
        $this->actingAs($this->player)->postJson(route('stop.invitations.store', $second->id), ['username' => 'otro2'])
            ->assertStatus(429)->assertJson(['error_code' => 'STOP_TOO_MANY_INVITATIONS_TODAY']);

        $admin = $this->stopStaff(User::factory()->create());
        $third = $this->room($admin);
        $this->actingAs($admin)->postJson(route('stop.invitations.store', $third->id), ['username' => 'invitada'])->assertOk();
    }

    #[Test]
    public function a_player_has_a_cap_of_open_rooms_and_of_rooms_per_day() : void
    {
        $payload = ['title' => 'Sala', 'categories_per_round' => 3];

        $this->actingAs($this->player)->postJson(route('stop.games.store'), $payload)->assertCreated();
        $this->actingAs($this->player)->postJson(route('stop.games.store'), $payload)->assertStatus(429)->assertJson(['error_code' => 'STOP_TOO_MANY_OPEN_ROOMS']);

        config(['stop.player_rooms.max_open' => 5, 'stop.max_open_rooms_per_host' => 5, 'stop.player_rooms.max_per_day' => 2]);
        $this->actingAs($this->player)->postJson(route('stop.games.store'), $payload)->assertCreated();
        $this->actingAs($this->player)->postJson(route('stop.games.store'), $payload)->assertStatus(429)->assertJson(['error_code' => 'STOP_TOO_MANY_ROOMS_TODAY']);

        $this->travel(25)->hours();
        $this->actingAs($this->player)->postJson(route('stop.games.store'), $payload)->assertCreated();
    }

    #[Test]
    public function a_player_host_can_ask_for_a_rematch_and_it_stays_private_even_if_the_room_was_inherited_as_public() : void
    {
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => 'Heredada', 'host_id' => $this->player->id, 'locale' => 'es', 'visibility' => 'public',
            'status' => 'finished', 'max_players' => 40, 'rounds_count' => 3, 'categories_per_round' => 4, 'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
        $game = StopGame::create(['room_id' => $room->id, 'status' => 'finished', 'finished_at' => now()]);
        StopPlayer::create(['game_id' => $game->id, 'user_id' => $this->player->id]);

        $newId = $this->actingAs($this->player)->postJson(route('stop.games.rematch', $game->id))->assertCreated()->json('game_id');

        $new = StopRoom::query()->findOrFail(StopGame::query()->findOrFail($newId)->room_id);
        $this->assertSame('private', $new->visibility);
        $this->assertSame(12, $new->max_players);
    }

    #[Test]
    public function a_player_title_without_text_or_with_a_blocked_word_is_refused_but_staff_titles_are_not_touched() : void
    {
        config(['stop.blocked_words' => ['malapalabra', 'frase prohibida']]);

        $this->actingAs($this->player)->postJson(route('stop.games.store'), ['title' => '<i></i>  ', 'categories_per_round' => 3])
            ->assertStatus(422)->assertJson(['error_code' => 'STOP_TITLE_NOT_ALLOWED']);
        $this->actingAs($this->player)->postJson(route('stop.games.store'), ['title' => 'Sala MALAPALABRA aquí', 'categories_per_round' => 3])
            ->assertStatus(422)->assertJson(['error_code' => 'STOP_TITLE_NOT_ALLOWED']);
        $this->actingAs($this->player)->postJson(route('stop.games.store'), ['title' => 'una frase Prohibida', 'categories_per_round' => 3])
            ->assertStatus(422);
        $this->actingAs($this->player)->postJson(route('stop.games.store'), ['title' => 'Sala de la palabra', 'categories_per_round' => 3])
            ->assertCreated();
    }

    #[Test]
    public function an_unverified_new_or_disabled_account_cannot_host() : void
    {
        $payload = ['title' => 'Sala', 'categories_per_round' => 3];

        $this->actingAs(User::factory()->unverified()->create(['created_at' => now()->subDays(5)]))->postJson(route('stop.games.store'), $payload)
            ->assertForbidden()->assertJson(['error_code' => 'STOP_HOST_EMAIL_UNVERIFIED']);
        $this->actingAs(User::factory()->create(['created_at' => now()->subHour()]))->postJson(route('stop.games.store'), $payload)
            ->assertForbidden()->assertJson(['error_code' => 'STOP_HOST_ACCOUNT_TOO_NEW']);

        config(['stop.player_rooms.enabled' => false]);
        $this->actingAs($this->player)->postJson(route('stop.games.store'), $payload)->assertForbidden()->assertJson(['error_code' => 'STOP_ROOM_CREATION_NOT_ALLOWED']);
    }

    #[Test]
    public function staff_keep_creating_public_rooms_as_before() : void
    {
        $admin = $this->stopStaff(User::factory()->create());

        $room = StopRoom::query()->where('code', $this->actingAs($admin)->postJson(route('stop.games.store'), [
            'title' => 'Abierta', 'visibility' => 'public', 'max_players' => 40, 'categories_per_round' => 3,
        ])->assertCreated()->json('code'))->firstOrFail();

        $this->assertSame('public', $room->visibility);
        $this->assertSame(40, $room->max_players);
    }

    #[Test]
    public function the_entry_page_tells_who_can_see_the_create_form_and_who_is_staff() : void
    {
        $this->actingAs($this->player)->get(route('stop.index'))->assertInertia(fn ($page) => $page->component('Games/Stop/Index')
            ->where('canCreate', true)->where('isStaff', false)->where('playerRoomMaxPlayers', 12));
        $this->actingAs(User::factory()->unverified()->create(['created_at' => now()->subDays(5)]))->get(route('stop.index'))
            ->assertInertia(fn ($page) => $page->where('canCreate', false)->where('isStaff', false));
        $this->actingAs($this->stopStaff(User::factory()->create()))->get(route('stop.index'))
            ->assertInertia(fn ($page) => $page->where('canCreate', true)->where('isStaff', true));
    }

    private function room(User $host) : StopGame
    {
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => 'Sala', 'host_id' => $host->id, 'visibility' => 'private', 'max_players' => 12,
            'rounds_count' => 3, 'categories_per_round' => 3, 'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
        $game = StopGame::create(['room_id' => $room->id, 'status' => 'waiting']);
        StopPlayer::create(['game_id' => $game->id, 'user_id' => $host->id]);

        return $game;
    }

    /** Un jugador con correo verificado y cuenta de varios días. */
    private function veteran() : User
    {
        return User::factory()->create(['created_at' => now()->subDays(5)]);
    }
}
