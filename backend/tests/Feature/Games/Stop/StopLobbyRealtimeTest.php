<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Services\StopGameService;
use App\Domains\Games\Stop\Services\StopPlayersBroadcaster;
use App\Domains\Games\Stop\Services\StopWatchdog;
use App\Events\Games\Stop\StopLobbyChanged;
use App\Events\Games\Stop\StopPlayersChanged;
use App\Http\Middleware\RoleMiddleware;
use App\Jobs\Games\Stop\PublishStopLobbyRoom;
use App\Jobs\Games\Stop\PublishStopPlayers;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\TestCase;

/** Lobby de Stop en tiempo real: avisos de salas públicas, nunca de privadas, y sin romper la acción si Reverb falla. */
class StopLobbyRealtimeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp() : void
    {
        parent::setUp();
        config(['stop.enabled' => true, 'stop.locales' => ['en', 'es']]);
        Queue::fake();
        $this->withoutMiddleware(RoleMiddleware::class);
        foreach (['Nombre', 'Animal', 'Ciudad'] as $name) {
            StopCategory::create(['name' => $name, 'slug' => Str::slug($name) . '-' . Str::random(4)]);
        }
    }

    #[Test]
    public function a_burst_of_joins_is_one_immediate_notice_and_one_final_notice_with_everyone() : void
    {
        config(['stop.lobby.coalesce_seconds' => 1]);
        Event::fake([StopLobbyChanged::class]);
        [$game, $room] = $this->room('Sala llena de gente');
        $service = app(StopGameService::class);

        foreach (User::factory()->count(5)->create() as $guest) {
            $service->join($game, (string) $guest->id);
        }

        Event::assertDispatchedTimes(StopLobbyChanged::class, 1); // el primero sale al instante
        Queue::assertPushed(PublishStopLobbyRoom::class, 1); // los otros cuatro: un solo aviso final

        (new PublishStopLobbyRoom((string) $game->id))->handle(app(\App\Domains\Games\Stop\Services\StopLobbyBroadcaster::class));

        Event::assertDispatchedTimes(StopLobbyChanged::class, 2);
        Event::assertDispatched(StopLobbyChanged::class, fn (StopLobbyChanged $e) => ($e->broadcastWith()['room']['players'] ?? null) === 6);
    }

    #[Test]
    public function a_burst_of_joins_is_one_immediate_players_notice_and_one_final_notice_with_everyone() : void
    {
        config(['stop.lobby.coalesce_seconds' => 1]);
        Event::fake([StopPlayersChanged::class]);
        [$game] = $this->room('Sala con ráfaga');
        $service = app(StopGameService::class);

        foreach (User::factory()->count(5)->create() as $guest) {
            $service->join($game, (string) $guest->id);
        }

        Event::assertDispatchedTimes(StopPlayersChanged::class, 1); // el primero sale al instante
        Queue::assertPushed(PublishStopPlayers::class, 1);          // los otros cuatro: un solo aviso final

        (new PublishStopPlayers((string) $game->id))->handle(app(StopPlayersBroadcaster::class));

        Event::assertDispatchedTimes(StopPlayersChanged::class, 2);
        $last = collect(Event::dispatched(StopPlayersChanged::class))->last()[0];
        $this->assertCount(6, $last->payload['players'], 'el aviso final lleva a todos los que entraron mientras tanto');
    }

    #[Test]
    public function a_host_change_inside_a_burst_is_not_lost_in_the_final_notice() : void
    {
        config(['stop.lobby.coalesce_seconds' => 1]);
        Event::fake([StopPlayersChanged::class]);
        [$game] = $this->room('Sala con cambio de anfitrión');
        $broadcaster = app(StopPlayersBroadcaster::class);

        $broadcaster->changed($game);                 // sale al instante
        $broadcaster->changed($game, hostChanged: true); // se junta
        $broadcaster->changed($game);                 // se junta

        Queue::assertPushed(PublishStopPlayers::class, 1);
        (new PublishStopPlayers((string) $game->id))->handle($broadcaster);

        $last = collect(Event::dispatched(StopPlayersChanged::class))->last()[0];
        $this->assertTrue($last->payload['host_changed']);

        // Y la marca se consume: el siguiente grupo no la hereda.
        $broadcaster->changed($game);
        $broadcaster->changed($game);
        (new PublishStopPlayers((string) $game->id))->handle($broadcaster);
        $this->assertFalse(collect(Event::dispatched(StopPlayersChanged::class))->last()[0]->payload['host_changed']);
    }

    #[Test]
    public function a_player_joining_a_public_room_announces_the_public_summary_once() : void
    {
        Event::fake([StopLobbyChanged::class]);
        [$game, $room, $host] = $this->room('Sala abierta');
        $guest = User::factory()->create();

        app(StopGameService::class)->join($game, (string) $guest->id);
        app(StopGameService::class)->join($game, (string) $guest->id); // repetido: no cambia nada, no avisa otra vez

        Event::assertDispatchedTimes(StopLobbyChanged::class, 1);
        Event::assertDispatched(StopLobbyChanged::class, function(StopLobbyChanged $e) use ($game, $room, $host) {
            $payload = $e->broadcastWith();

            $this->assertSame('upsert', $payload['action']);
            $this->assertEqualsCanonicalizing(['game_id', 'title', 'locale', 'host', 'players', 'max_players', 'rounds', 'round_seconds'], array_keys($payload['room']));
            $this->assertSame(2, $payload['room']['players']);
            $this->assertSame((string) $game->id, $payload['room']['game_id']);
            // Solo el nombre de usuario del anfitrión y nunca el código de acceso.
            $this->assertSame($host->username, $payload['room']['host']);
            $this->assertStringNotContainsString($room->code, json_encode($payload));

            return true;
        });
    }

    #[Test]
    public function a_reverb_outage_never_breaks_joining() : void
    {
        Log::spy();
        Event::listen(StopLobbyChanged::class, fn () => throw new RuntimeException('Reverb caído'));
        [$game] = $this->room('Con Reverb caído');
        $guest = User::factory()->create();

        $player = app(StopGameService::class)->join($game, (string) $guest->id);

        $this->assertTrue(StopPlayer::query()->whereKey($player->id)->exists());
        Log::shouldHaveReceived('warning')->once();
    }

    #[Test]
    public function joining_announces_the_names_to_the_waiting_room_even_if_private_and_stays_small() : void
    {
        config(['stop.lobby.coalesce_seconds' => 0]); // aquí se comprueba el contenido del aviso, no la ventana de juntado
        Event::fake([StopPlayersChanged::class]);
        [$game] = $this->room('Sala secreta', 'private');
        StopRoom::query()->update(['max_players' => 50]);
        foreach (range(1, 49) as $i) {
            app(StopGameService::class)->join($game, (string) User::factory()->create(['username' => 'jugador_' . $i])->id);
        }

        Event::assertDispatchedTimes(StopPlayersChanged::class, 49);
        $last = collect(Event::dispatched(StopPlayersChanged::class))->last()[0];
        $this->assertCount(50, $last->payload['players']);
        $this->assertSame(['user_id', 'name'], array_keys($last->payload['players'][0]));
        $this->assertLessThan(10_000, strlen(json_encode($last->broadcastWith())), 'cabe en un mensaje de Reverb (10 KB)');
    }

    #[Test]
    public function leaving_a_waiting_room_updates_the_lobby_count_and_the_players_list() : void
    {
        config(['stop.lobby.coalesce_seconds' => 0]); // aquí se comprueba el contenido del aviso, no la ventana de juntado
        [$game, , $host] = $this->room('Sala abierta');
        $guest = User::factory()->create();
        app(StopGameService::class)->join($game, (string) $guest->id);
        Event::fake([StopLobbyChanged::class, StopPlayersChanged::class]);

        app(StopGameService::class)->leave($game, (string) $guest->id);

        Event::assertDispatched(StopLobbyChanged::class, fn (StopLobbyChanged $e) => $e->broadcastWith()['room']['players'] === 1);
        Event::assertDispatched(StopPlayersChanged::class, fn (StopPlayersChanged $e) => array_column($e->payload['players'], 'user_id') === [(string) $host->id]);
    }

    #[Test]
    public function private_rooms_never_announce_anything() : void
    {
        Event::fake([StopLobbyChanged::class]);
        [$game, , $host] = $this->room('Secreta', visibility: 'private');

        app(StopGameService::class)->join($game, (string) User::factory()->create()->id);
        $this->actingAs($host)->postJson(route('stop.games.start', $game->id))->assertOk();

        Event::assertNotDispatched(StopLobbyChanged::class);
    }

    #[Test]
    public function starting_a_room_removes_it_from_every_lobby() : void
    {
        Event::fake([StopLobbyChanged::class]);
        [$game, , $host] = $this->room('Empieza');
        app(StopGameService::class)->join($game, (string) User::factory()->create()->id);

        $this->actingAs($host)->postJson(route('stop.games.start', $game->id))->assertOk();

        Event::assertDispatched(StopLobbyChanged::class, fn (StopLobbyChanged $e) => $e->action === 'remove' && $e->gameId === (string) $game->id && $e->room === null);
    }

    #[Test]
    public function the_final_notice_does_nothing_if_the_room_already_started_or_closed() : void
    {
        config(['stop.lobby.coalesce_seconds' => 1]);
        Event::fake([StopLobbyChanged::class]);
        [$game] = $this->room('Sala que empieza');
        $game->update(['status' => 'playing']);

        (new PublishStopLobbyRoom((string) $game->id))->handle(app(\App\Domains\Games\Stop\Services\StopLobbyBroadcaster::class));

        Event::assertNotDispatched(StopLobbyChanged::class);
    }

    #[Test]
    public function the_lobby_channel_is_private_and_follows_the_stop_switch() : void
    {
        $this->assertSame('private-stop.lobby', (new StopLobbyChanged('remove', '1'))->broadcastOn()->name);

        $driver = Broadcast::driver();
        $verify = new ReflectionMethod($driver, 'verifyUserCanAccessChannel');
        $can = function(User $u) use ($driver, $verify) : bool {
            $request = Request::create('/broadcasting/auth', 'POST');
            $request->setUserResolver(fn () => $u);

            try {
                $verify->invoke($driver, $request, 'stop.lobby');

                return true;
            } catch (AccessDeniedHttpException) {
                return false;
            }
        };

        $user = User::factory()->create();
        $this->assertTrue($can($user));

        config(['stop.enabled' => false]);
        $this->assertFalse($can($user), 'Con Stop apagado nadie debe suscribirse al lobby.');
    }

    #[Test]
    public function the_watchdog_removes_an_abandoned_room_it_cancels() : void
    {
        Event::fake([StopLobbyChanged::class]);
        [$game] = $this->room('Abandonada');
        $game->forceFill(['created_at' => now()->subHours(3)])->save();

        app(StopWatchdog::class)->sweep();

        $this->assertSame('cancelled', $game->refresh()->status);
        Event::assertDispatched(StopLobbyChanged::class, fn (StopLobbyChanged $e) => $e->action === 'remove' && $e->gameId === (string) $game->id);
    }

    #[Test]
    public function with_coalescing_off_every_join_is_announced() : void
    {
        config(['stop.lobby.coalesce_seconds' => 0]);
        Event::fake([StopLobbyChanged::class]);
        [$game] = $this->room('Sin juntar');

        foreach (User::factory()->count(3)->create() as $guest) {
            app(StopGameService::class)->join($game, (string) $guest->id);
        }

        Event::assertDispatchedTimes(StopLobbyChanged::class, 3);
        Queue::assertNotPushed(PublishStopLobbyRoom::class);
    }

    /** @return array{0: StopGame, 1: StopRoom, 2: User} */
    private function room(string $title, string $visibility = 'public') : array
    {
        $host = User::factory()->create(['first_name' => 'Nombre', 'last_name' => 'Real']);
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => $title, 'host_id' => $host->id, 'locale' => 'en', 'visibility' => $visibility,
            'status' => 'waiting', 'max_players' => 20, 'rounds_count' => 3, 'categories_per_round' => 3, 'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
        $game = StopGame::create(['room_id' => $room->id, 'status' => 'waiting']);
        StopPlayer::create(['game_id' => $game->id, 'user_id' => $host->id]);

        return [$game, $room, $host];
    }
}
