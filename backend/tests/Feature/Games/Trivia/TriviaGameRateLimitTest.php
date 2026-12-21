<?php

namespace Tests\Feature\Games\Trivia;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Las rutas de responder y de power-up tienen límite por (jugador + partida):
 * un uso normal (una respuesta por pregunta, pocos power-ups) nunca lo alcanza.
 */
class TriviaGameRateLimitTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
        RateLimiter::clear('trivia-answer');
    }

    #[Test]
    public function another_player_is_not_affected_by_the_limit() : void
    {
        $spammer = $this->makePlayer();
        $other = $this->makePlayer();

        for ($i = 0; $i < 21; $i++) {
            $this->actingAs($spammer)->postJson('/trivia-game/game/g-1/power-up', ['type' => 'skip']);
        }

        $this->actingAs($other)->postJson('/trivia-game/game/g-1/power-up', ['type' => 'skip'])->assertStatus(422);
    }

    #[Test]
    public function answers_are_limited_per_player_and_game() : void
    {
        $player = $this->makePlayer();
        $payload = ['question_id' => 'q1', 'selected_option_index' => 0, 'response_time_ms' => 1000];

        for ($i = 0; $i < 40; $i++) {
            $this->actingAs($player)->postJson('/trivia-game/game/g-1/answer', $payload)->assertStatus(422);
        }

        $this->actingAs($player)->postJson('/trivia-game/game/g-1/answer', $payload)->assertStatus(429);
        // Otra partida del mismo jugador tiene su propio contador.
        $this->actingAs($player)->postJson('/trivia-game/game/g-2/answer', $payload)->assertStatus(422);
    }

    #[Test]
    public function power_ups_are_limited_per_player_and_game() : void
    {
        $player = $this->makePlayer();

        for ($i = 0; $i < 20; $i++) {
            $this->actingAs($player)->postJson('/trivia-game/game/g-1/power-up', ['type' => 'skip'])->assertStatus(422);
        }

        $this->actingAs($player)->postJson('/trivia-game/game/g-1/power-up', ['type' => 'skip'])->assertStatus(429);
    }

    private function makePlayer() : User
    {
        $role = Role::where('name', 'player')->where('guard_name', 'web')->first();
        if (! $role) {
            $role = new Role(['name' => 'player', 'guard_name' => 'web', 'prefix' => 'PLAYER', 'type' => 'web', 'status' => true]);
            $role->id = (string) random_int(520000000000000000, 529999999999999999);
            $role->save();
        }

        $user = User::factory()->create();
        $user->assignRole('player');

        return $user;
    }
}
