<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopGameBan;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Services\StopGameRunner;
use App\Domains\Games\Stop\Services\StopGameService;
use App\Events\Games\Stop\StopGameFinished;
use App\Events\Games\Stop\StopPlayerRemoved;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\MakesStopStaff;
use Tests\TestCase;

/** Moderar salas: el anfitrión expulsa mientras espera; un admin expulsa y cierra en cualquier momento. */
class StopRoomModerationTest extends TestCase
{
    use MakesStopStaff;
    use RefreshDatabase;

    private User $admin;

    private User $guest;

    private User $host;

    private User $troll;

    protected function setUp() : void
    {
        parent::setUp();
        config(['stop.enabled' => true, 'stop.locales' => ['en', 'es'], 'stop.min_seconds_before_stop' => 0]);
        Queue::fake();
        [$this->host, $this->guest, $this->troll] = User::factory()->count(3)->create(['created_at' => now()->subDays(5)])->all();
        $this->admin = $this->stopStaff(User::factory()->create());
    }

    #[Test]
    public function an_admin_can_close_a_waiting_room_and_it_leaves_the_lobby() : void
    {
        $game = $this->waitingGame('public');

        $this->actingAs($this->admin)->postJson(route('stop.admin.rooms.close', $game->id))->assertOk();

        $this->assertSame('cancelled', $game->refresh()->status);
        $this->assertSame([], $this->actingAs($this->guest)->getJson(route('stop.lobby'))->json('rooms'));
    }

    #[Test]
    public function an_admin_removes_a_player_mid_game_keeping_their_points_and_a_closed_room_is_cancelled_for_everyone() : void
    {
        $game = $this->waitingGame('private');
        $this->seedCategories();
        $round = app(StopGameService::class)->start($game);
        StopPlayer::query()->where(['game_id' => $game->id, 'user_id' => $this->troll->id])->update(['total_score' => 120]);

        $this->actingAs($this->admin)->postJson(route('stop.admin.rooms.remove', [$game->id, $this->troll->id]))->assertOk();

        $gone = StopPlayer::query()->where(['game_id' => $game->id, 'user_id' => $this->troll->id])->firstOrFail();
        $this->assertNotNull($gone->left_at);
        $this->assertSame(120, (int) $gone->total_score);
        $this->assertTrue(StopGameBan::query()->where(['game_id' => $game->id, 'user_id' => $this->troll->id])->exists());

        Event::fake([StopGameFinished::class]);
        $this->actingAs($this->admin)->postJson(route('stop.admin.rooms.close', $game->id))->assertOk();
        $this->assertSame('cancelled', $game->refresh()->status);
        $this->assertSame('cancelled', StopRoom::query()->findOrFail($game->room_id)->status);
        Event::assertDispatched(StopGameFinished::class, fn (StopGameFinished $e) => $e->payload['status'] === 'cancelled');

        // El cierre de ronda que ya estaba programado no puntúa ni anuncia nada en una partida cancelada.
        app(StopGameRunner::class)->closeRound((string) $round->id, now()->addMinutes(5));
        $this->assertNotSame('closed', StopRound::query()->findOrFail($round->id)->status);

        $this->actingAs($this->admin)->postJson(route('stop.admin.rooms.close', $game->id))->assertStatus(409)->assertJson(['error_code' => 'STOP_ROOM_ALREADY_CLOSED']);
    }

    #[Test]
    public function only_the_host_can_remove_and_never_the_host_nor_during_a_game() : void
    {
        $game = $this->waitingGame('private');

        $this->actingAs($this->guest)->postJson(route('stop.games.kick', [$game->id, $this->troll->id]))->assertForbidden()->assertJson(['error_code' => 'STOP_NOT_HOST']);
        $this->actingAs(User::factory()->create())->postJson(route('stop.games.kick', [$game->id, $this->troll->id]))->assertNotFound();
        $this->actingAs($this->host)->postJson(route('stop.games.kick', [$game->id, $this->host->id]))->assertStatus(422)->assertJson(['error_code' => 'STOP_CANNOT_REMOVE_HOST']);
        $this->actingAs($this->host)->postJson(route('stop.games.kick', [$game->id, User::factory()->create()->id]))->assertNotFound();

        $this->seedCategories();
        app(StopGameService::class)->start($game);
        $this->actingAs($this->host)->postJson(route('stop.games.kick', [$game->id, $this->troll->id]))->assertStatus(409)->assertJson(['error_code' => 'STOP_KICK_NOT_AVAILABLE']);
        $this->assertSame(0, StopGameBan::query()->count());
    }

    #[Test]
    public function players_cannot_use_the_admin_moderation_and_the_page_lists_open_rooms_without_codes_or_practice() : void
    {
        $game = $this->waitingGame('private');
        $practice = StopRoom::create(['code' => strtoupper(Str::random(8)), 'title' => 'Práctica', 'host_id' => $this->host->id, 'is_practice' => true, 'status' => 'playing', 'max_players' => 4, 'rounds_count' => 1, 'categories_per_round' => 3, 'round_seconds' => 30, 'grace_seconds' => 5]);
        StopGame::create(['room_id' => $practice->id, 'status' => 'playing']);

        $this->actingAs($this->host)->postJson(route('stop.admin.rooms.close', $game->id))->assertStatus(403);
        $this->actingAs($this->host)->postJson(route('stop.admin.rooms.remove', [$game->id, $this->troll->id]))->assertStatus(403);
        $this->assertSame('waiting', $game->refresh()->status);

        $page = $this->actingAs($this->admin)->get(route('stop.admin.rooms'))->assertOk()->viewData('page')['props'];
        $this->assertCount(1, $page['rooms'], 'la práctica no sale');
        $room = $page['rooms'][0];
        $this->assertSame((string) $game->id, $room['game_id']);
        $this->assertSame($this->host->username, $room['host']);
        $this->assertEqualsCanonicalizing([$this->host->username, $this->guest->username, $this->troll->username], array_column($room['players'], 'name'));
        $this->assertStringNotContainsString(StopRoom::query()->findOrFail($game->room_id)->code, json_encode($page));
    }

    #[Test]
    public function the_host_removes_a_player_who_cannot_come_back_by_code_listing_or_invitation() : void
    {
        $game = $this->waitingGame('private');
        Event::fake([StopPlayerRemoved::class]);

        $this->actingAs($this->host)->postJson(route('stop.games.kick', [$game->id, $this->troll->id]))->assertOk();

        $this->assertFalse(StopPlayer::query()->where(['game_id' => $game->id, 'user_id' => $this->troll->id])->exists());
        $this->assertTrue(StopGameBan::query()->where(['game_id' => $game->id, 'user_id' => $this->troll->id, 'by_user_id' => $this->host->id])->exists());
        Event::assertDispatched(StopPlayerRemoved::class, fn (StopPlayerRemoved $e) => $e->payload['user_id'] === (string) $this->troll->id);

        $room = StopRoom::query()->findOrFail($game->room_id);
        $this->actingAs($this->troll)->postJson(route('stop.games.join'), ['code' => $room->code])->assertForbidden()->assertJson(['error_code' => 'STOP_REMOVED_FROM_ROOM']);

        $room->update(['visibility' => 'public']);
        $this->actingAs($this->troll)->postJson(route('stop.games.join-public', $game->id))->assertForbidden()->assertJson(['error_code' => 'STOP_REMOVED_FROM_ROOM']);

        $this->actingAs($this->host)->postJson(route('stop.invitations.store', $game->id), ['username' => $this->troll->username])
            ->assertForbidden()->assertJson(['error_code' => 'STOP_REMOVED_FROM_ROOM']);
        $this->assertTrue(StopPlayer::query()->where(['game_id' => $game->id, 'user_id' => $this->guest->id])->exists(), 'los demás siguen dentro');
    }

    private function seedCategories() : void
    {
        foreach (['animal', 'fruit', 'color', 'object'] as $slug) {
            StopCategory::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug), 'name_es' => ucfirst($slug), 'is_active' => true]);
        }
    }

    private function waitingGame(string $visibility) : StopGame
    {
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => 'Sala', 'host_id' => $this->host->id, 'visibility' => $visibility, 'max_players' => 12,
            'rounds_count' => 2, 'categories_per_round' => 3, 'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
        $games = app(StopGameService::class);
        $game = $games->createGame($room);
        foreach ([$this->host, $this->guest, $this->troll] as $user) {
            $games->join($game, (string) $user->id);
        }

        return $game;
    }
}
