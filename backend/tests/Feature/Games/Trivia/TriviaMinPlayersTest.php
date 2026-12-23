<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Actions\JoinRoomAction;
use App\Domains\Games\Trivia\Actions\StartGameAction;
use App\Domains\Games\Trivia\Exceptions\Room\TriviaRoomException;
use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Mínimo de jugadores para iniciar y bloqueo del anfitrión como jugador. */
class TriviaMinPlayersTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
        Queue::fake();

        foreach ([1, 2] as $n) {
            TriviaQuestion::create([
                'question_text' => "Pregunta {$n}", 'options' => ['A', 'B', 'C', 'D'], 'correct_option_index' => 2,
                'time_limit_seconds' => 15, 'is_active' => true,
            ]);
        }
    }

    public function test_a_free_room_can_start_with_a_single_player() : void
    {
        $room = $this->room();
        $this->join($room, 1);

        $state = app(StartGameAction::class)->execute((string) $room->id, null, []);

        $this->assertNotEmpty($state->gameId);
    }

    public function test_a_room_with_a_prize_needs_the_minimum_players_to_start() : void
    {
        $room = $this->room(['prize_amount' => 50]);
        $this->join($room, 2);

        try {
            app(StartGameAction::class)->execute((string) $room->id, null, []);
            $this->fail('Con 2 jugadores una sala con premio no debería iniciar.');
        } catch (TriviaRoomException $e) {
            $this->assertSame(422, $e->httpStatus());
            $this->assertStringContainsString('al menos 3 jugadores', $e->getMessage());
        }
        $this->assertSame('waiting', $room->fresh()->status);

        $this->join($room, 1);
        $state = app(StartGameAction::class)->execute((string) $room->id, null, []);
        $this->assertNotEmpty($state->gameId);
    }

    public function test_the_host_cannot_join_their_own_room() : void
    {
        $host = User::factory()->create();
        $room = $this->room(['host_id' => (string) $host->id]);

        try {
            app(JoinRoomAction::class)->execute((string) $room->id, (string) $host->id, 'Anfitrión');
            $this->fail('El anfitrión no debería poder inscribirse.');
        } catch (TriviaRoomException $e) {
            $this->assertSame(403, $e->httpStatus());
        }

        $this->assertSame(0, DB::connection('pgsql_trivia')->table('trivia_participants')->where('room_id', (string) $room->id)->count());
    }

    public function test_the_scheduled_start_waits_while_the_minimum_is_not_reached() : void
    {
        $room = $this->room(['prize_amount' => 50, 'scheduled_at' => now()->subMinute()]);
        $this->join($room, 2);

        Artisan::call('trivia:start-scheduled-rooms');
        $this->assertSame('waiting', $room->fresh()->status);

        $this->join($room, 1);
        Artisan::call('trivia:start-scheduled-rooms');
        $this->assertSame('playing', $room->fresh()->status);
    }

    private function join(TriviaRoom $room, int $n) : void
    {
        $join = app(JoinRoomAction::class);
        for ($i = 0; $i < $n; $i++) {
            $user = User::factory()->create();
            $join->execute((string) $room->id, (string) $user->id, 'Jugador ' . Str::random(4));
        }
    }

    private function room(array $extra = []) : TriviaRoom
    {
        return TriviaRoom::create(array_merge([
            'code' => 'MP' . strtoupper(Str::random(4)), 'title' => 'Sala mínimo', 'host_id' => '1', 'status' => 'waiting',
            'max_players' => 10, 'question_count' => 2, 'time_per_question' => 30,
        ], $extra));
    }
}
