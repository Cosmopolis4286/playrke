<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Services\StopBalanceReport;
use App\Events\Games\Stop\StopRematchReady;
use App\Http\Middleware\RoleMiddleware;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Revancha: el anfitrión repite la sala con los mismos ajustes y quienes jugaron entran con un clic, aunque sea privada. */
class StopRematchTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\MakesStopStaff;

    private User $guest;

    private User $host;

    private User $left;

    private User $outsider;

    protected function setUp() : void
    {
        parent::setUp();
        config(['stop.enabled' => true, 'stop.locales' => ['en', 'es']]);
        $this->withoutMiddleware(RoleMiddleware::class);
        Queue::fake();
        [$this->host, $this->guest, $this->left, $this->outsider] = User::factory()->count(4)->create()->all();
        $this->stopStaff($this->host);
    }

    #[Test]
    public function creating_it_twice_returns_the_same_room_and_only_the_host_of_a_finished_game_can() : void
    {
        $game = $this->finishedGame();

        $this->actingAs($this->guest)->postJson(route('stop.games.rematch', $game->id))->assertStatus(403);
        $first = $this->actingAs($this->host)->postJson(route('stop.games.rematch', $game->id))->assertCreated()->json('game_id');
        $second = $this->actingAs($this->host)->postJson(route('stop.games.rematch', $game->id))->assertCreated()->json('game_id');

        $this->assertSame($first, $second);
        $this->assertSame(2, StopRoom::count());

        $running = $this->finishedGame();
        $running->update(['status' => 'playing']);
        $this->actingAs($this->host)->postJson(route('stop.games.rematch', $running->id))->assertStatus(409)->assertJson(['error_code' => 'STOP_REMATCH_NOT_AVAILABLE']);
    }

    #[Test]
    public function it_respects_the_open_rooms_limit_and_the_balance_report_counts_rematches() : void
    {
        config(['stop.max_open_rooms_per_host' => 1]);
        $a = $this->finishedGame();
        $b = $this->finishedGame();
        $this->actingAs($this->host)->postJson(route('stop.games.rematch', $a->id))->assertCreated();

        $this->actingAs($this->host)->postJson(route('stop.games.rematch', $b->id))->assertStatus(429)->assertJson(['error_code' => 'STOP_TOO_MANY_OPEN_ROOMS']);

        $report = app(StopBalanceReport::class)->generate();
        $this->assertSame(1, $report['rematches']);
        $this->assertSame(2, $report['games']);
    }

    #[Test]
    public function joining_before_the_rematch_exists_or_after_it_started_is_refused() : void
    {
        $game = $this->finishedGame();
        $this->actingAs($this->guest)->postJson(route('stop.games.rematch.join', $game->id))->assertStatus(409);

        $new = StopGame::findOrFail($this->actingAs($this->host)->postJson(route('stop.games.rematch', $game->id))->json('game_id'));
        $new->update(['status' => 'playing']);

        $this->actingAs($this->guest)->postJson(route('stop.games.rematch.join', $game->id))->assertStatus(409);
        $this->actingAs($this->host)->postJson(route('stop.games.rematch', $game->id))->assertStatus(409); // no se abre una segunda
    }

    #[Test]
    public function players_who_stayed_join_with_one_click_even_if_private_and_outsiders_or_leavers_cannot() : void
    {
        $game = $this->finishedGame('private');
        $new = StopGame::findOrFail($this->actingAs($this->host)->postJson(route('stop.games.rematch', $game->id))->json('game_id'));

        $this->actingAs($this->guest)->postJson(route('stop.games.rematch.join', $game->id))->assertOk()->assertJsonPath('game_id', (string) $new->id);
        $this->actingAs($this->guest)->postJson(route('stop.games.rematch.join', $game->id))->assertOk(); // idempotente
        $this->assertSame(2, StopPlayer::where('game_id', $new->id)->count());

        $this->actingAs($this->outsider)->postJson(route('stop.games.rematch.join', $game->id))->assertStatus(409)->assertJson(['error_code' => 'STOP_REMATCH_NOT_AVAILABLE']);
        $this->actingAs($this->left)->postJson(route('stop.games.rematch.join', $game->id))->assertStatus(409);
        $this->assertSame(2, StopPlayer::where('game_id', $new->id)->count());
        // La sala privada sigue cerrada a quien no jugó: ni por id ni listada.
        $this->actingAs($this->outsider)->postJson(route('stop.games.join-public', $new->id))->assertStatus(404);
    }

    #[Test]
    public function the_host_creates_a_rematch_with_the_same_settings_and_a_new_code_and_players_are_told() : void
    {
        $game = $this->finishedGame('private');
        Event::fake([StopRematchReady::class]);

        $response = $this->actingAs($this->host)->postJson(route('stop.games.rematch', $game->id))->assertCreated();
        $new = StopGame::findOrFail($response->json('game_id'));
        $oldRoom = StopRoom::findOrFail($game->room_id);
        $newRoom = StopRoom::findOrFail($new->room_id);

        $this->assertSame('waiting', $new->status);
        $this->assertNotSame($oldRoom->code, $newRoom->code);
        foreach (['title', 'locale', 'visibility', 'max_players', 'rounds_count', 'categories_per_round', 'round_seconds', 'grace_seconds'] as $field) {
            $this->assertEquals($oldRoom->{$field}, $newRoom->{$field}, $field);
        }
        $this->assertSame((string) $this->host->id, (string) $newRoom->host_id);
        $this->assertSame(1, StopPlayer::where('game_id', $new->id)->count(), 'solo entra el anfitrión');
        $this->assertSame((string) $new->id, (string) $game->refresh()->rematch_game_id);
        Event::assertDispatched(StopRematchReady::class, fn ($e) => $e->broadcastWith()['rematch_game_id'] === (string) $new->id && ! array_key_exists('code', $e->broadcastWith()));
    }

    #[Test]
    public function the_snapshot_offers_the_rematch_only_while_it_is_open_and_only_to_participants() : void
    {
        $game = $this->finishedGame();
        $this->actingAs($this->guest)->getJson(route('stop.games.show', $game->id))->assertOk()->assertJsonPath('game.rematch_game_id', null);

        $newId = $this->actingAs($this->host)->postJson(route('stop.games.rematch', $game->id))->json('game_id');
        $this->actingAs($this->guest)->getJson(route('stop.games.show', $game->id))->assertJsonPath('game.rematch_game_id', $newId);
        // Sala pública recién terminada: el ajeno la mira (sin poder unirse a la revancha: eso exige ser jugador).
        $this->actingAs($this->outsider)->getJson(route('stop.games.show', $game->id))->assertOk()->assertJsonPath('viewer', 'spectator');
        $this->actingAs($this->outsider)->postJson(route('stop.games.rematch.join', $game->id))->assertJsonPath('success', false);

        StopGame::findOrFail($newId)->update(['status' => 'cancelled']);
        $this->actingAs($this->guest)->getJson(route('stop.games.show', $game->id))->assertJsonPath('game.rematch_game_id', null);
    }

    private function finishedGame(string $visibility = 'public') : StopGame
    {
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => 'Sala', 'host_id' => $this->host->id, 'locale' => 'es', 'visibility' => $visibility,
            'status' => 'finished', 'max_players' => 12, 'rounds_count' => 4, 'categories_per_round' => 5, 'round_seconds' => 75, 'grace_seconds' => 5,
        ]);
        $game = StopGame::create(['room_id' => $room->id, 'status' => 'finished', 'finished_at' => now()]);
        foreach ([$this->host, $this->guest] as $user) {
            StopPlayer::create(['game_id' => $game->id, 'user_id' => $user->id]);
        }
        StopPlayer::create(['game_id' => $game->id, 'user_id' => $this->left->id, 'left_at' => now()]);

        return $game;
    }
}
