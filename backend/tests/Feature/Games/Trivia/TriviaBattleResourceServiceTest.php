<?php

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Exceptions\Battle\TriviaBattleException;
use App\Domains\Games\Trivia\Models\TriviaGame;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Services\TriviaBattleResourceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Energía de Trivia Battle: el saldo nunca queda negativo ni por encima del
 * tope, y repetir una acción (misma clave de idempotencia) no cobra dos veces.
 */
class TriviaBattleResourceServiceTest extends TestCase
{
    use RefreshDatabase;
    private const OTHER = '910000000000000002';

    private const PLAYER = '910000000000000001';

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    private string $gameId;

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();

        $room = TriviaRoom::create([
            'code' => strtoupper(Str::random(6)),
            'title' => 'Sala Battle',
            'host_id' => '900000000000000001',
            'status' => 'playing',
            'max_players' => 2,
            'question_count' => 5,
            'time_per_question' => 15,
        ]);
        $this->gameId = (string) TriviaGame::create([
            'room_id' => (string) $room->id,
            'game_code' => strtoupper(Str::random(6)),
            'status' => 'playing',
            'time_per_question' => 15,
        ])->id;

        $this->service()->ensurePlayer($this->gameId, self::PLAYER);
        $this->service()->ensurePlayer($this->gameId, self::OTHER);
    }

    #[Test]
    public function a_player_outside_the_battle_cannot_spend() : void
    {
        $this->expectException(TriviaBattleException::class);
        $this->service()->spendEnergy($this->gameId, '910000000000000099', 10, 'k');
    }

    #[Test]
    public function a_repeated_key_is_scoped_to_the_player() : void
    {
        $this->service()->grantEnergy($this->gameId, self::PLAYER, 50, 'correct');
        $this->service()->grantEnergy($this->gameId, self::OTHER, 50, 'correct');

        $this->service()->spendEnergy($this->gameId, self::PLAYER, 30, 'k');
        $other = $this->service()->spendEnergy($this->gameId, self::OTHER, 30, 'k');

        $this->assertFalse($other['replayed']);
        $this->assertSame(20, $this->service()->energyOf($this->gameId, self::OTHER));
    }

    #[Test]
    public function energy_is_capped_at_the_maximum() : void
    {
        $this->service()->grantEnergy($this->gameId, self::PLAYER, 90, 'correct');
        $result = $this->service()->grantEnergy($this->gameId, self::PLAYER, 30, 'correct');

        $this->assertSame(TriviaBattleResourceService::MAX_ENERGY, $result['energy']);
        $this->assertSame(10, $result['gained']);
    }

    #[Test]
    public function ensure_player_is_idempotent_and_starts_at_zero() : void
    {
        $this->service()->ensurePlayer($this->gameId, self::PLAYER);

        $this->assertSame(0, $this->service()->energyOf($this->gameId, self::PLAYER));
        $this->assertSame(2, DB::connection('pgsql_trivia')->table('trivia_battle_players')->where('game_id', $this->gameId)->count());
    }

    #[Test]
    public function events_get_a_monotonic_sequence_per_game() : void
    {
        $this->service()->grantEnergy($this->gameId, self::PLAYER, 40, 'correct');
        $this->service()->grantEnergy($this->gameId, self::OTHER, 40, 'correct');
        $this->service()->spendEnergy($this->gameId, self::PLAYER, 30, 'k');

        $sequences = DB::connection('pgsql_trivia')->table('trivia_game_events')
            ->where('game_id', $this->gameId)->orderBy('sequence')->pluck('sequence')->map(fn ($s) => (int) $s)->all();

        $this->assertSame([1, 2, 3], $sequences);
    }

    #[Test]
    public function insufficient_energy_changes_nothing() : void
    {
        $this->service()->grantEnergy($this->gameId, self::PLAYER, 20, 'correct');

        try {
            $this->service()->spendEnergy($this->gameId, self::PLAYER, 30, 'key-1');
            $this->fail('Debía rechazarse por energía insuficiente.');
        } catch (TriviaBattleException) {
        }

        $this->assertSame(20, $this->service()->energyOf($this->gameId, self::PLAYER));
        $this->assertSame(0, DB::connection('pgsql_trivia')->table('trivia_game_events')->where('idempotency_key', 'key-1')->count());
    }

    #[Test]
    public function many_attempts_never_overspend() : void
    {
        $this->service()->grantEnergy($this->gameId, self::PLAYER, 100, 'correct');

        $accepted = 0;
        foreach (range(1, 10) as $i) {
            try {
                $this->service()->spendEnergy($this->gameId, self::PLAYER, 30, "k{$i}");
                $accepted++;
            } catch (TriviaBattleException) {
            }
        }

        $this->assertSame(3, $accepted);
        $this->assertSame(10, $this->service()->energyOf($this->gameId, self::PLAYER));
    }

    #[Test]
    public function non_positive_amounts_are_rejected() : void
    {
        $this->expectException(TriviaBattleException::class);
        $this->service()->grantEnergy($this->gameId, self::PLAYER, 0, 'x');
    }

    #[Test]
    public function repeating_the_same_key_charges_once_and_returns_the_original_result() : void
    {
        $this->service()->grantEnergy($this->gameId, self::PLAYER, 100, 'correct');

        $first = $this->service()->spendEnergy($this->gameId, self::PLAYER, 30, 'same');
        $second = $this->service()->spendEnergy($this->gameId, self::PLAYER, 30, 'same');

        $this->assertFalse($first['replayed']);
        $this->assertTrue($second['replayed']);
        $this->assertSame(70, $second['energy']);
        $this->assertSame(70, $this->service()->energyOf($this->gameId, self::PLAYER));
    }

    #[Test]
    public function spending_deducts_and_audits_the_action() : void
    {
        $this->service()->grantEnergy($this->gameId, self::PLAYER, 50, 'correct');

        $result = $this->service()->spendEnergy($this->gameId, self::PLAYER, 30, 'key-1', ['ability' => 'time_drain']);

        $this->assertSame(20, $result['energy']);
        $this->assertFalse($result['replayed']);
        $event = DB::connection('pgsql_trivia')->table('trivia_game_events')
            ->where('game_id', $this->gameId)->where('idempotency_key', 'key-1')->first();
        $payload = json_decode($event->payload, true);
        $this->assertSame('battle_energy_spent', $event->type);
        $this->assertSame(50, $payload['energy_before']);
        $this->assertSame(20, $payload['energy_after']);
        $this->assertSame('time_drain', $payload['ability']);
    }

    private function service() : TriviaBattleResourceService
    {
        return app(TriviaBattleResourceService::class);
    }
}
