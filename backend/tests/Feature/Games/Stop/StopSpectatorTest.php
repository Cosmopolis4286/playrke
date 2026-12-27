<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Services\StopGameService;
use App\Domains\Games\Stop\Services\StopRoundService;
use App\Http\Middleware\RoleMiddleware;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\TestCase;

/** Modo espectador: mirar una partida pública en curso sin jugarla y sin ver nada que un jugador no vea. */
class StopSpectatorTest extends TestCase
{
    use RefreshDatabase;

    private User $guest;

    private User $host;

    private User $watcher;

    protected function setUp() : void
    {
        parent::setUp();
        Cache::flush();
        config(['stop.enabled' => true, 'stop.min_seconds_before_stop' => 0, 'stop.countdown_seconds' => 0]);
        $this->withoutMiddleware(RoleMiddleware::class);
        foreach (['Nombre', 'Animal', 'Ciudad'] as $n) {
            StopCategory::create(['name' => $n, 'slug' => Str::slug($n) . '-' . Str::random(4)]);
        }
        [$this->host, $this->guest, $this->watcher] = [User::factory()->create(), User::factory()->create(), User::factory()->create()];
    }

    #[Test]
    public function a_private_room_cannot_be_watched_and_answers_404_like_a_missing_game() : void
    {
        [$game] = $this->playingGame(visibility: 'private');

        $this->actingAs($this->watcher)->getJson(route('stop.games.show', $game->id))->assertNotFound();
        $this->assertFalse($this->canJoinChannel($this->watcher, $game->id));
    }

    #[Test]
    public function a_spectator_cannot_answer_press_stop_report_or_vote() : void
    {
        [$game, $round] = $this->playingGame();
        $this->actingAs($this->watcher);

        $this->putJson(route('stop.rounds.answer', $round->id), ['category_id' => $round->category_ids[0], 'text' => 'hola'])->assertNotFound();
        $this->postJson(route('stop.rounds.stop', $round->id))->assertNotFound();
        $this->assertDatabaseCount('stop_answers', 0);
        $this->assertSame(0, \App\Domains\Games\Stop\Models\StopPlayer::query()->where(['game_id' => $game->id, 'user_id' => $this->watcher->id])->count(), 'mirar no te mete como jugador');
    }

    #[Test]
    public function a_stranger_can_watch_a_public_game_in_progress_and_sees_what_a_player_sees() : void
    {
        [$game, $round] = $this->playingGame();
        app(StopRoundService::class)->saveAnswer($round->id, (string) $this->guest->id, $round->category_ids[0], 'secreto', CarbonImmutable::now());

        $res = $this->actingAs($this->watcher)->getJson(route('stop.games.show', $game->id))->assertOk();

        $res->assertJsonPath('viewer', 'spectator')->assertJsonPath('game.status', 'playing')->assertJsonPath('room.code', null);
        $this->assertSame([], (array) $res->json('my_answers'), 'el espectador no tiene respuestas propias');
        $this->assertNull($res->json('reveal'));
        $this->assertStringNotContainsString('secreto', $res->getContent(), 'las respuestas de una ronda abierta no se filtran');
    }

    #[Test]
    public function a_waiting_game_is_not_watchable_but_a_finished_one_is_only_for_a_few_minutes() : void
    {
        $room = $this->room('public');
        $waiting = app(StopGameService::class)->createGame($room);
        $this->actingAs($this->watcher)->getJson(route('stop.games.show', $waiting->id))->assertNotFound();

        [$game] = $this->playingGame();
        $game->update(['status' => 'finished', 'finished_at' => now()->subMinutes(5)]);
        $this->actingAs($this->watcher)->getJson(route('stop.games.show', $game->id))->assertOk();

        $game->update(['finished_at' => now()->subMinutes(30)]);
        $this->actingAs($this->watcher)->getJson(route('stop.games.show', $game->id))->assertNotFound();
    }

    #[Test]
    public function players_and_the_host_keep_their_own_role() : void
    {
        [$game] = $this->playingGame();

        $this->actingAs($this->guest)->getJson(route('stop.games.show', $game->id))->assertOk()->assertJsonPath('viewer', 'player');
        $this->actingAs($this->host)->getJson(route('stop.games.show', $game->id))->assertOk()->assertJsonPath('viewer', 'host');
    }

    #[Test]
    public function the_live_channel_admits_a_spectator_of_a_public_game_only() : void
    {
        [$game] = $this->playingGame();

        $this->assertTrue($this->canJoinChannel($this->watcher, $game->id));
        $this->assertTrue($this->canJoinChannel($this->guest, $game->id));

        config(['stop.spectate.enabled' => false]);
        $this->assertFalse($this->canJoinChannel($this->watcher, $game->id));
        $this->assertTrue($this->canJoinChannel($this->guest, $game->id), 'los jugadores no dependen del modo espectador');
    }

    #[Test]
    public function the_lobby_lists_public_games_in_progress_with_my_flag_and_never_private_ones() : void
    {
        [$public] = $this->playingGame(title: 'Pública');
        $this->playingGame(visibility: 'private', title: 'Privada');

        $asWatcher = $this->actingAs($this->watcher)->getJson(route('stop.lobby'))->assertOk()->json('live');
        $this->assertCount(1, $asWatcher);
        $this->assertSame('Pública', $asWatcher[0]['title']);
        $this->assertSame((string) $public->id, $asWatcher[0]['game_id']);
        $this->assertFalse($asWatcher[0]['mine']);
        $this->assertSame(2, $asWatcher[0]['players']);

        Cache::flush();
        $this->assertTrue($this->actingAs($this->guest)->getJson(route('stop.lobby'))->json('live.0.mine'));
    }

    #[Test]
    public function watching_can_be_switched_off() : void
    {
        [$game] = $this->playingGame();
        config(['stop.spectate.enabled' => false]);

        $this->actingAs($this->watcher)->getJson(route('stop.games.show', $game->id))->assertNotFound();
        $this->assertSame([], app(\App\Domains\Games\Stop\Services\StopLobby::class)->liveRooms((string) $this->watcher->id));
    }

    private function canJoinChannel(User $user, string $gameId) : bool
    {
        $driver = Broadcast::driver();
        $verify = new ReflectionMethod($driver, 'verifyUserCanAccessChannel');
        $request = Request::create('/broadcasting/auth', 'POST');
        $request->setUserResolver(fn () => $user);

        try {
            $verify->invoke($driver, $request, "stop.game.{$gameId}");

            return true;
        } catch (AccessDeniedHttpException) {
            return false;
        }
    }

    /** @return array{0: StopGame, 1: \App\Domains\Games\Stop\Models\StopRound} */
    private function playingGame(string $visibility = 'public', string $title = 'Sala') : array
    {
        $room = $this->room($visibility, $title);
        $games = app(StopGameService::class);
        $game = $games->createGame($room);
        $games->join($game, (string) $this->host->id);
        $games->join($game, (string) $this->guest->id);

        return [$game, $games->start($game, CarbonImmutable::now())];
    }

    private function room(string $visibility, string $title = 'Sala') : StopRoom
    {
        return StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => $title, 'host_id' => $this->host->id, 'visibility' => $visibility,
            'max_players' => 10, 'rounds_count' => 2, 'categories_per_round' => 2, 'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
    }
}
