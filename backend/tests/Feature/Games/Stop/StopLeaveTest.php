<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Services\StopRoundService;
use App\Events\Games\Stop\StopPlayersChanged;
use App\Http\Middleware\RoleMiddleware;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Salir de Stop: el anfitrión pasa la sala al jugador más antiguo, y quien abandona una partida en curso conserva sus puntos. */
class StopLeaveTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<User> */
    private array $users = [];

    protected function setUp() : void
    {
        parent::setUp();
        config(['stop.enabled' => true, 'stop.locales' => ['en', 'es']]);
        $this->withoutMiddleware(RoleMiddleware::class);
        Queue::fake();
        foreach (['a', 'b', 'c'] as $name) {
            $this->users[] = User::factory()->create(['username' => $name]);
        }
    }

    #[Test]
    public function a_finished_or_cancelled_game_cannot_be_left() : void
    {
        [$a, $b] = $this->users;
        $game = $this->room('waiting', [$a, $b]);
        $game->update(['status' => 'finished']);

        $this->actingAs($b)->postJson(route('stop.games.leave', $game->id))->assertStatus(409);
    }

    #[Test]
    public function leaving_a_game_in_progress_keeps_the_points_blocks_answers_and_is_idempotent() : void
    {
        [$a, $b, $c] = $this->users;
        foreach (['Nombre', 'Animal', 'Ciudad', 'Color'] as $name) {
            StopCategory::create(['name' => $name, 'slug' => Str::slug($name)]);
        }
        $game = $this->room('playing', [$a, $b, $c]);
        $round = app(StopRoundService::class)->startRound($game, now());
        $categoryId = (string) $round->category_ids[0];
        StopPlayer::where(['game_id' => $game->id, 'user_id' => $b->id])->update(['total_score' => 40]);
        $this->travelTo($round->started_at->addSeconds(5));

        $this->actingAs($b)->postJson(route('stop.games.leave', $game->id))->assertOk();
        $this->actingAs($b)->postJson(route('stop.games.leave', $game->id))->assertOk();

        $player = StopPlayer::where(['game_id' => $game->id, 'user_id' => $b->id])->firstOrFail();
        $this->assertNotNull($player->left_at);
        $this->assertSame(40, $player->total_score, 'conserva sus puntos en la clasificación');

        $this->actingAs($b)->putJson(route('stop.rounds.answer', $round->id), ['category_id' => $categoryId, 'text' => $round->letter . 'x'])
            ->assertStatus(403)->assertJson(['error_code' => 'STOP_PLAYER_LEFT']);
        $this->actingAs($b)->postJson(route('stop.rounds.stop', $round->id))->assertStatus(403)->assertJson(['error_code' => 'STOP_PLAYER_LEFT']);
        $this->actingAs($c)->putJson(route('stop.rounds.answer', $round->id), ['category_id' => $categoryId, 'text' => $round->letter . 'x'])->assertOk();

        $standings = collect($this->actingAs($a)->getJson(route('stop.games.show', $game->id))->json('standings'))->keyBy('user_id');
        $this->assertTrue($standings[(string) $b->id]['left']);
        $this->assertFalse($standings[(string) $a->id]['left']);
        $this->assertSame(40, $standings[(string) $b->id]['total_score']);
    }

    #[Test]
    public function the_balance_report_counts_players_who_abandoned_finished_games() : void
    {
        [$a, $b, $c] = $this->users;
        $game = $this->room('playing', [$a, $b, $c]);
        StopPlayer::where(['game_id' => $game->id, 'user_id' => $c->id])->update(['left_at' => now()]);
        $game->update(['status' => 'finished', 'finished_at' => now()]);

        $report = app(\App\Domains\Games\Stop\Services\StopBalanceReport::class)->generate();

        $this->assertSame(1, $report['players_left']);
        $this->assertSame(3, $report['players']);
    }

    #[Test]
    public function the_host_leaving_a_waiting_room_hands_it_to_the_longest_standing_player_and_announces_it() : void
    {
        [$a, $b, $c] = $this->users;
        $game = $this->room('waiting', [$a, $b, $c]);
        Event::fake([StopPlayersChanged::class]);

        $this->actingAs($a)->postJson(route('stop.games.leave', $game->id))->assertOk();

        $room = StopRoom::findOrFail($game->room_id);
        $this->assertSame((string) $b->id, (string) $room->host_id, 'el que llevaba más tiempo dentro');
        $this->assertSame('waiting', $room->status);
        $this->assertFalse(StopPlayer::where(['game_id' => $game->id, 'user_id' => $a->id])->exists());
        Event::assertDispatched(StopPlayersChanged::class, fn ($e) => ($e->broadcastWith()['host_changed'] ?? null) === true && count($e->broadcastWith()['players']) === 2);

        // El nuevo anfitrión ya ve el código y puede empezar; el anterior ya no participa (404, como un extraño).
        $this->actingAs($b)->getJson(route('stop.games.show', $game->id))->assertOk()->assertJsonPath('room.is_host', true)->assertJsonPath('room.code', $room->code);
        $this->actingAs($c)->getJson(route('stop.games.show', $game->id))->assertOk()->assertJsonPath('room.is_host', false)->assertJsonPath('room.code', null);
        $this->actingAs($a)->postJson(route('stop.games.start', $game->id))->assertStatus(404);
    }

    #[Test]
    public function the_last_player_leaving_closes_the_room_and_a_regular_player_leaving_keeps_the_host() : void
    {
        [$a, $b] = $this->users;
        $game = $this->room('waiting', [$a, $b]);

        $this->actingAs($b)->postJson(route('stop.games.leave', $game->id))->assertOk();
        $this->assertSame((string) $a->id, (string) StopRoom::findOrFail($game->room_id)->host_id);

        $this->actingAs($a)->postJson(route('stop.games.leave', $game->id))->assertOk();
        $this->assertSame('cancelled', $game->refresh()->status);
        $this->assertSame('cancelled', StopRoom::findOrFail($game->room_id)->status);
    }

    /** @param list<User> $players el primero es el anfitrión; entran en ese orden */
    private function room(string $status, array $players) : StopGame
    {
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => 'Sala', 'host_id' => $players[0]->id, 'locale' => 'es', 'visibility' => 'public',
            'status' => $status, 'max_players' => 20, 'rounds_count' => 3, 'categories_per_round' => 3, 'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
        $game = StopGame::create(['room_id' => $room->id, 'status' => $status]);
        foreach ($players as $p) {
            StopPlayer::create(['game_id' => $game->id, 'user_id' => $p->id]);
        }

        return $game;
    }
}
