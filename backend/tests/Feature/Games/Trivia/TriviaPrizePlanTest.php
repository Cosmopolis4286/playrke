<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Services\PrizeDistributionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Quién cobra qué: puestos sin dueño suben a los demás, los empates se dividen, sin aciertos no se paga. */
class TriviaPrizePlanTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
    }

    #[Test]
    public function fewer_players_than_paid_places_also_renormalize() : void
    {
        $plan = $this->plan([[1, 4, 1000], [2, 4, 2000]]);

        $this->assertEqualsWithDelta(100.0, array_sum($plan), 0.0001);
        $this->assertGreaterThan($plan['p2'], $plan['p1']);
    }

    #[Test]
    public function nobody_with_correct_answers_means_nothing_is_paid() : void
    {
        $this->assertSame([], $this->plan([[1, 0, 1000], [2, 0, 1100]]));
    }

    #[Test]
    public function the_same_correct_answers_with_a_different_time_is_not_a_tie() : void
    {
        $plan = $this->plan([[1, 5, 1000], [2, 5, 1200], [3, 5, 1400]]);

        $this->assertEqualsWithDelta(60.0, $plan['p1'], 0.0001);
        $this->assertEqualsWithDelta(25.0, $plan['p2'], 0.0001);
        $this->assertEqualsWithDelta(15.0, $plan['p3'], 0.0001);
    }

    #[Test]
    public function the_share_of_places_nobody_earned_goes_up_to_those_who_did() : void
    {
        // Un solo jugador con aciertos entre 4: se lleva todo el premio, no solo el 60 %.
        $plan = $this->plan([[1, 3, 1000], [2, 0, 1500], [3, 0, 1600], [4, 0, 1700]]);
        $this->assertSame(['p1'], array_keys($plan));
        $this->assertEqualsWithDelta(100.0, $plan['p1'], 0.0001);

        // Dos con aciertos: 60/25 reescalados a 100 (proporcional a sus porcentajes).
        $plan = $this->plan([[1, 3, 1000], [2, 2, 1000], [3, 0, 1000]]);
        $this->assertEqualsWithDelta(100 * 60 / 85, $plan['p1'], 0.0001);
        $this->assertEqualsWithDelta(100 * 25 / 85, $plan['p2'], 0.0001);
        $this->assertEqualsWithDelta(100.0, array_sum($plan), 0.0001, 'El bote completo se reparte, nada queda en la casa.');
    }

    #[Test]
    public function tied_players_split_the_places_they_occupy_equally() : void
    {
        // Empate por el 1.º (mismos aciertos y mismo tiempo): suman 60 + 25 y se reparten por igual; el 3.º cobra su 15.
        $plan = $this->plan([[1, 5, 1000], [2, 5, 1000], [3, 3, 1000]]);
        $this->assertEqualsWithDelta(42.5, $plan['p1'], 0.0001);
        $this->assertEqualsWithDelta(42.5, $plan['p2'], 0.0001);
        $this->assertEqualsWithDelta(15.0, $plan['p3'], 0.0001);

        // Empate que cruza el último puesto pago: 3.º y 4.º suman 15 + 0.
        $plan = $this->plan([[1, 5, 1000], [2, 4, 1000], [3, 3, 1000], [4, 3, 1000]]);
        $this->assertEqualsWithDelta(7.5, $plan['p3'], 0.0001);
        $this->assertEqualsWithDelta(7.5, $plan['p4'], 0.0001);

        // Todos empatados: partes iguales.
        $plan = $this->plan([[1, 2, 1000], [2, 2, 1000], [3, 2, 1000]]);
        $this->assertEqualsWithDelta(100 / 3, $plan['p1'], 0.0001);
        $this->assertEqualsWithDelta(100.0, array_sum($plan), 0.0001);
    }

    #[Test]
    public function with_every_place_taken_the_default_split_is_paid_as_is() : void
    {
        $plan = $this->plan([[1, 5, 1000], [2, 4, 1000], [3, 3, 1000], [4, 2, 1000], [5, 1, 1000]]);

        $this->assertEqualsWithDelta(60.0, $plan['p1'], 0.0001);
        $this->assertEqualsWithDelta(25.0, $plan['p2'], 0.0001);
        $this->assertEqualsWithDelta(15.0, $plan['p3'], 0.0001);
        $this->assertArrayNotHasKey('p4', $plan);
        $this->assertArrayNotHasKey('p5', $plan);
    }

    /** @param array<int, array{0:int,1:int,2:int}> $rows [posición, aciertos, tiempo medio ms] @return array<string,float> */
    private function plan(array $rows) : array
    {
        $room = TriviaRoom::create([
            'code' => 'PP' . strtoupper(substr(uniqid(), -6)), 'title' => 'Sala', 'host_id' => '1', 'status' => 'closed',
            'max_players' => 20, 'question_count' => 5, 'time_per_question' => 15,
            'prize_model' => 'guaranteed', 'prize_amount' => 100, 'prize_currency_id' => '1',
        ]);

        $ranks = array_map(fn ($r) => [
            'playerId' => 'p' . $r[0], 'position' => $r[0], 'correctAnswers' => $r[1], 'avgTimeMs' => (float) $r[2],
        ], $rows);

        $out = [];
        foreach (app(PrizeDistributionService::class)->planPayouts($room, $ranks) as $item) {
            $out[$item['playerId']] = $item['amount'];
        }

        return $out;
    }
}
