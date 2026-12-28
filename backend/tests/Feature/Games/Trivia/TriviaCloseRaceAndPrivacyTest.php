<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Exceptions\Room\TriviaRoomException;
use App\Domains\Games\Trivia\Models\TriviaGame;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Models\TriviaScore;
use App\Domains\Games\Trivia\Services\RoomService;
use App\Http\Middleware\MultiPermissionMiddleware;
use App\Http\Middleware\RoleMiddleware;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Cierre de sala sin carreras con inicio/inscripción, y privacidad del ranking y del historial de partidas. */
class TriviaCloseRaceAndPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private static int $idCounter = 0;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
    }

    #[Test]
    public function a_player_only_lists_their_own_games_while_an_admin_sees_all() : void
    {
        $this->withoutMiddleware(RoleMiddleware::class);
        $me = $this->makeUser('player');
        $other = $this->makeUser('player');
        $admin = $this->makeUser('admin');

        $mine = $this->game($this->room('finished', 'MINE01'));
        $theirs = $this->game($this->room('finished', 'PRIV99'));
        TriviaScore::create(['game_id' => (string) $mine->id, 'player_id' => (string) $me->id, 'final_score' => 10, 'position' => 1]);
        TriviaScore::create(['game_id' => (string) $theirs->id, 'player_id' => (string) $other->id, 'final_score' => 10, 'position' => 1]);

        $this->actingAs($me)->get('/trivia/games')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('games.data', 1)
                ->where('games.data.0.room_code', 'MINE01')
                ->where('stats.total', 1));

        $this->actingAs($admin)->get('/trivia/games')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('games.data', 2)->where('stats.total', 2));
    }

    #[Test]
    public function a_room_that_started_meanwhile_cannot_be_claimed() : void
    {
        $room = $this->room('waiting');
        $stale = TriviaRoom::find($room->id);          // lo que leyó el administrador
        $room->update(['status' => 'playing']);        // el anfitrión inicia justo después de esa lectura
        $this->assertSame('waiting', $stale->status);

        try {
            app(RoomService::class)->claimForClosure((string) $room->id);
            $this->fail('Debía rechazar el cierre de una partida en curso.');
        } catch (TriviaRoomException $e) {
            $this->assertSame(409, $e->httpStatus());
        }
        $this->assertSame('playing', $room->fresh()->status);
    }

    #[Test]
    public function admin_close_ends_the_room_as_closed_and_never_touches_one_in_play() : void
    {
        $this->withoutMiddleware(RoleMiddleware::class);
        $admin = $this->makeUser('admin');
        $waiting = $this->room('waiting');
        $playing = $this->room('playing');

        $this->actingAs($admin)->delete("/trivia-rooms/{$waiting->id}");
        $this->assertSame('closed', $waiting->fresh()->status);

        $this->actingAs($admin)->delete("/trivia-rooms/{$playing->id}")->assertSessionHas('error');
        $this->assertSame('playing', $playing->fresh()->status);
    }

    #[Test]
    public function claiming_a_waiting_room_blocks_start_and_join_before_refunding() : void
    {
        $room = $this->room('waiting');
        $this->assertTrue($room->canStart());

        $previous = app(RoomService::class)->claimForClosure((string) $room->id);

        $this->assertSame('waiting', $previous);
        $fresh = $room->fresh();
        $this->assertSame('cancelling', $fresh->status);
        $this->assertFalse($fresh->canStart(), 'El anfitrión ya no puede iniciar la sala que se está cerrando.');
    }

    #[Test]
    public function joining_a_room_is_rate_limited_per_player_and_room() : void
    {
        $this->withoutMiddleware(RoleMiddleware::class);
        $player = $this->makeUser('player');

        // La sala no existe (404): da igual, el límite cuenta cada intento antes de llegar al controlador.
        for ($i = 0; $i < 10; $i++) {
            $this->assertNotSame(429, $this->actingAs($player)->postJson('/trivia-game/room/999999999999/join')->getStatusCode());
        }

        $this->actingAs($player)->postJson('/trivia-game/room/999999999999/join')->assertStatus(429);

        // Otra sala tiene su propia cuenta.
        $this->assertNotSame(429, $this->actingAs($player)->postJson('/trivia-game/room/888888888888/join')->getStatusCode());
    }

    #[Test]
    public function the_leaderboard_shows_usernames_not_full_names() : void
    {
        $this->withoutMiddleware([MultiPermissionMiddleware::class, RoleMiddleware::class]);
        config(['rankings.trivia_min_games' => 1]);
        $viewer = $this->makeUser('player');
        $star = User::factory()->create(['first_name' => 'Maria', 'last_name' => 'Gonzalez', 'username' => 'estrella77']);
        $game = $this->game($this->room('finished'));
        TriviaScore::create(['game_id' => (string) $game->id, 'player_id' => (string) $star->id, 'final_score' => 500, 'correct_answers' => 5, 'position' => 1, 'is_winner' => true]);

        $this->actingAs($viewer)->get('/trivia/leaderboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('players.0.name', 'estrella77')
                ->where('globalStats.top_name', 'estrella77'));
    }

    private function game(TriviaRoom $room) : TriviaGame
    {
        return TriviaGame::create([
            'room_id' => (string) $room->id, 'game_code' => strtoupper(Str::random(6)), 'status' => 'finished',
            'total_questions' => 5, 'time_per_question' => 15, 'player_count' => 1, 'started_at' => now(),
        ]);
    }

    private function makeUser(string $roleName) : User
    {
        $role = Role::where('name', $roleName)->where('guard_name', 'web')->first();
        if (! $role) {
            $role = new Role(['name' => $roleName, 'guard_name' => 'web', 'prefix' => strtoupper($roleName), 'type' => 'web', 'status' => true]);
            $role->id = $this->nextId();
            $role->save();
        }
        $user = User::factory()->create();
        $user->assignRole($roleName);

        return $user;
    }

    private function nextId() : string
    {
        return (string) (600000000000000000 + (++self::$idCounter));
    }

    private function room(string $status, ?string $code = null) : TriviaRoom
    {
        return TriviaRoom::create([
            'code' => $code ?? 'CR' . strtoupper(Str::random(5)), 'title' => 'Sala', 'host_id' => $this->nextId(), 'status' => $status,
            'max_players' => 10, 'question_count' => 5, 'time_per_question' => 15,
        ]);
    }
}
