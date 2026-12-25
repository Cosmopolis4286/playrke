<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Actions\JoinRoomAction;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Services\TriviaRoomAccess;
use App\Http\Middleware\RoleMiddleware;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

/** El sondeo de la sala de espera es liviano (sin la lista de jugadores) y la autorización de canal se recuerda. */
class TriviaRoomStateEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    /** @var array<int, User> */
    private array $players;

    private TriviaRoom $room;

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
        Cache::flush();
        Queue::fake();
        $this->withoutMiddleware(RoleMiddleware::class);

        $this->room = TriviaRoom::create([
            'code' => 'ST' . strtoupper(Str::random(4)), 'title' => 'Estado', 'host_id' => '1', 'status' => 'waiting',
            'max_players' => 10, 'question_count' => 2, 'time_per_question' => 30,
        ]);
        $this->players = [User::factory()->create(), User::factory()->create()];
        foreach ($this->players as $i => $player) {
            app(JoinRoomAction::class)->execute((string) $this->room->id, (string) $player->id, "Jugador {$i}");
        }
    }

    public function test_a_granted_channel_access_is_remembered_and_forgotten_when_the_player_leaves() : void
    {
        $access = app(TriviaRoomAccess::class);
        $roomId = (string) $this->room->id;
        $this->assertTrue($access->canAccessRoom($this->players[0], $roomId));

        // Lo concedido se recuerda: aunque la fila desaparezca, dentro de la vigencia sigue valiendo.
        DB::connection('pgsql_trivia')->table('trivia_participants')->where('room_id', $roomId)->delete();
        $this->assertTrue($access->canAccessRoom($this->players[0], $roomId));

        TriviaRoomAccess::forget((string) $this->players[0]->id, $roomId);
        $this->assertFalse($access->canAccessRoom($this->players[0], $roomId));
        // Lo negado nunca se recuerda.
        $this->assertFalse($access->canAccessRoom(User::factory()->create(), $roomId));
    }

    public function test_an_unknown_code_is_a_404() : void
    {
        $this->actingAs($this->players[0])->getJson(route('trivia.room.state', 'NOEXISTE'))->assertNotFound();
    }

    public function test_the_game_id_is_only_for_enrolled_players() : void
    {
        DB::connection('pgsql_trivia')->table('trivia_games')->insert([
            'id' => '900000000000000001', 'room_id' => $this->room->id, 'game_code' => 'ABC123', 'status' => 'playing',
            'total_questions' => 2, 'time_per_question' => 30, 'player_count' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->room->update(['status' => 'playing']);

        $this->actingAs($this->players[0])->getJson(route('trivia.room.state', $this->room->code))->assertOk()->assertJsonPath('gameId', '900000000000000001');
        // El id de la partida es solo de los inscritos.
        $this->actingAs(User::factory()->create())->getJson(route('trivia.room.state', $this->room->code))->assertOk()->assertJsonPath('gameId', null);
    }

    public function test_the_player_list_is_only_returned_when_asked_for() : void
    {
        $players = $this->actingAs($this->players[0])->getJson(route('trivia.room.state', $this->room->code) . '?players=1')
            ->assertOk()->json('players');

        $this->assertCount(2, $players);
        $this->assertEqualsCanonicalizing(array_map(fn ($u) => (string) $u->id, $this->players), array_column($players, 'id'));
    }

    public function test_the_poll_returns_only_the_room_state_not_the_player_list() : void
    {
        $json = $this->actingAs($this->players[0])->getJson(route('trivia.room.state', $this->room->code))->assertOk()
            ->assertJsonPath('status', 'waiting')->assertJsonMissingPath('players')->json();

        $this->assertArrayHasKey('scheduledAt', $json);
        $this->assertNull($json['gameId']);
    }
}
