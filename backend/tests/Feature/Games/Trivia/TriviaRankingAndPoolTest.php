<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Actions\JoinRoomAction;
use App\Domains\Games\Trivia\Actions\StartGameAction;
use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Models\TriviaScore;
use App\Domains\Games\Trivia\Services\GameEngineService;
use App\Domains\Games\Trivia\Services\PrizeDistributionService;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletMovement;
use App\Models\Currency;
use App\Models\MovementType;
use App\Models\User;
use Database\Seeders\MovementTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

/** El ranking sigue la puntuación visible y el pozo suma lo realmente pagado. */
class TriviaRankingAndPoolTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    protected function setUp() : void
    {
        parent::setUp();
        (new MovementTypeSeeder)->run();
        MovementType::forgetCatalogCache();
        Redis::flushall();
        Queue::fake();
    }

    public function test_the_final_ranking_follows_the_score_the_players_see() : void
    {
        $room = $this->room(['question_count' => 1]);
        TriviaQuestion::create(['question_text' => 'P1', 'options' => ['A', 'B', 'C', 'D'], 'correct_option_index' => 0, 'is_active' => true]);
        $fast = User::factory()->create();
        $steady = User::factory()->create();
        $join = app(JoinRoomAction::class);
        $join->execute((string) $room->id, (string) $fast->id, 'Rapido');
        $join->execute((string) $room->id, (string) $steady->id, 'Constante');
        $gameId = app(StartGameAction::class)->execute((string) $room->id, null, [])->gameId;

        // «Rápido» acertó menos pero suma más puntos (rapidez/rachas); «Constante» acertó más.
        foreach ([[$fast, 900, 1], [$steady, 600, 2]] as [$user, $points, $correct]) {
            TriviaScore::create([
                'game_id' => $gameId, 'player_id' => (string) $user->id, 'final_score' => $points,
                'correct_answers' => $correct, 'wrong_answers' => 0, 'average_response_time_ms' => 2000,
                'max_streak' => $correct, 'total_questions' => 2,
            ]);
        }

        app(GameEngineService::class)->finishGame($gameId);

        $positions = TriviaScore::where('game_id', $gameId)->pluck('position', 'player_id');
        $this->assertSame(1, (int) $positions[(string) $fast->id]);
        $this->assertSame(2, (int) $positions[(string) $steady->id]);
    }

    public function test_the_pool_adds_what_players_actually_paid_without_the_bonus_part() : void
    {
        $currency = Currency::firstOrCreate(['iso_code' => 'USD'], ['name' => 'Dollar', 'type' => 'FIAT']);
        // Sala multidivisa: entry_fee queda vacío y la cuota vive en fee_by_currency.
        $room = $this->room([
            'prize_model' => 'pool', 'prize_currency_id' => (string) $currency->id,
            'fee_by_currency' => [(string) $currency->id => 10], 'platform_rake_percent' => 0,
        ]);

        $cash = $this->player($currency, balance: 100, bonus: 0);
        $withBonus = $this->player($currency, balance: 100, bonus: 4);
        $join = app(JoinRoomAction::class);
        $join->execute((string) $room->id, (string) $cash->id, 'Efectivo');
        $join->execute((string) $room->id, (string) $withBonus->id, 'Bono');

        $bonusPaid = (float) (WalletMovement::where('user_id', $withBonus->id)
            ->where('type', WalletMovement::TYPE_TRIVIA_ENTRY)->first()->metadata['bonus_amount'] ?? 0);
        $this->assertGreaterThan(0, $bonusPaid, 'La entrada debía consumir bono para este test.');

        $payouts = app(PrizeDistributionService::class)->resolvePrizePayouts($room->fresh(), 2);

        // 10 en efectivo + (10 - bono) del otro: el bono no es dinero retirable.
        $this->assertEqualsWithDelta(10 + 10 - $bonusPaid, array_sum(array_column($payouts, 'amount')), 0.0001);
    }

    private function player(Currency $currency, float $balance, float $bonus) : User
    {
        $user = User::factory()->create();
        Wallet::create(['user_id' => $user->id, 'currency_id' => $currency->id, 'balance' => $balance, 'bonus_balance' => $bonus, 'status' => 'ACTIVE']);

        return $user;
    }

    private function room(array $extra = []) : TriviaRoom
    {
        return TriviaRoom::create(array_merge([
            'code' => 'RK' . strtoupper(Str::random(4)), 'title' => 'Ranking', 'host_id' => '1', 'status' => 'waiting',
            'max_players' => 10, 'question_count' => 2, 'time_per_question' => 15,
        ], $extra));
    }
}
