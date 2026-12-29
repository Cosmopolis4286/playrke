<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Models\TriviaScore;
use App\Domains\Games\Trivia\Services\GameEngineService;
use App\Domains\Games\Trivia\Services\TriviaPvpMatcher;
use App\Domains\Games\Trivia\Services\TriviaPvpOptions;
use App\Domains\Games\Trivia\Services\TriviaPvpQueue;
use App\Domains\Wallet\Models\Wallet;
use App\Models\BaseModel;
use App\Models\Currency;
use App\Models\MovementType;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\MovementTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/** Trivia PvP: cola, emparejamiento, cobro al emparejar, reparto del pozo con comisión y anti-colusión. */
class TriviaPvpTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    private Currency $usd;

    protected function setUp() : void
    {
        parent::setUp();
        (new MovementTypeSeeder)->run();
        MovementType::forgetCatalogCache();
        Redis::flushall();
        Queue::fake();

        $this->usd = Currency::firstOrCreate(['iso_code' => 'USD'], ['name' => 'Dollar', 'type' => 'FIAT', 'symbol' => '$', 'status' => 'ACTIVE']);
        $this->usd->update(['status' => 'ACTIVE']);
        config([
            'trivia.pvp.enabled' => true,
            'trivia.pvp.entries' => ['USD' => [5.0, 10.0]],
            'trivia.pvp.sizes' => [2, 3, 10],
            'trivia.pvp.rake_percent' => 10,
            'trivia.pvp.questions' => 1,
            'trivia.pvp.payouts' => [2 => [100], 3 => [70, 30], 10 => [100]],
        ]);
        TriviaQuestion::create(['question_text' => 'P1', 'options' => ['A', 'B', 'C', 'D'], 'correct_option_index' => 0, 'is_active' => true]);
    }

    public function test_a_player_who_can_no_longer_pay_fails_alone_and_the_others_keep_searching() : void
    {
        [$a, $broke] = [$this->player(100), $this->player(100)];
        $this->search($a);
        $this->search($broke);
        Wallet::where('user_id', $broke->id)->update(['balance' => 1]); // gastó su saldo mientras esperaba

        $this->assertSame(0, app(TriviaPvpMatcher::class)->matchBucket((string) $this->usd->id, 5.0, 2));

        $this->assertSame('failed', $this->tickets()->where('user_id', $broke->id)->value('status'));
        $this->assertSame('insufficient_funds', $this->tickets()->where('user_id', $broke->id)->value('fail_reason'));
        $this->assertSame('searching', $this->tickets()->where('user_id', $a->id)->value('status'));
        $this->assertSame(100.0, $this->balance($a), 'no se cobró a nadie');
        $this->assertSame(0, TriviaRoom::count(), 'no se creó ninguna sala');
    }

    public function test_a_table_of_three_pays_two_places_by_the_configured_split() : void
    {
        $players = [$this->player(100), $this->player(100), $this->player(100)];
        foreach ($players as $p) {
            $this->search($p, 5.0, 3);
        }

        $this->assertSame(1, app(TriviaPvpMatcher::class)->matchBucket((string) $this->usd->id, 5.0, 3));
        $gameId = (string) $this->tickets()->first()->game_id;

        foreach ($players as $i => $p) {
            TriviaScore::updateOrCreate(['game_id' => $gameId, 'player_id' => (string) $p->id], [
                'final_score' => 900 - $i * 300, 'correct_answers' => 3 - $i, 'wrong_answers' => $i,
                'average_response_time_ms' => 2000, 'max_streak' => 1, 'total_questions' => 3,
            ]);
        }
        app(GameEngineService::class)->finishGame($gameId);

        // Pozo 15, comisión 1,5, neto 13,5: 70 % = 9,45 y 30 % = 4,05; el tercero no cobra.
        $this->assertEqualsWithDelta(100 - 5 + 9.45, $this->balance($players[0]), 0.001);
        $this->assertEqualsWithDelta(100 - 5 + 4.05, $this->balance($players[1]), 0.001);
        $this->assertEqualsWithDelta(95.0, $this->balance($players[2]), 0.001);
    }

    public function test_far_ratings_wait_for_the_window_to_widen() : void
    {
        config(['trivia.pvp.rating_window' => 100, 'trivia.pvp.rating_widen_per_10s' => 100]);
        [$a, $b] = [$this->player(100), $this->player(100)];
        $this->search($a);
        $this->search($b);
        $this->tickets()->where('user_id', $a->id)->update(['rating' => 1000]);
        $this->tickets()->where('user_id', $b->id)->update(['rating' => 1600]);

        $cid = (string) $this->usd->id;
        $this->assertSame(0, app(TriviaPvpMatcher::class)->matchBucket($cid, 5.0, 2), 'recién llegados: 600 puntos de diferencia no se juntan');

        $this->tickets()->update(['created_at' => now()->subSeconds(60)]); // 60 s de espera → ventana de 100 + 6×100
        $this->assertSame(1, app(TriviaPvpMatcher::class)->matchBucket($cid, 5.0, 2));
    }

    public function test_nobody_is_charged_while_searching_and_expiring_moves_no_money() : void
    {
        $user = $this->player(100);
        $this->search($user);

        $this->assertSame(100.0, $this->balance($user));

        $this->tickets()->update(['expires_at' => now()->subSecond()]);
        $this->assertSame(1, app(TriviaPvpQueue::class)->expireStale());
        $this->assertSame('expired', $this->tickets()->value('status'));
        $this->assertSame(100.0, $this->balance($user));
    }

    public function test_players_on_the_same_network_or_device_are_never_seated_together() : void
    {
        [$a, $b, $c] = [$this->player(100), $this->player(100), $this->player(100)];
        $queue = app(TriviaPvpQueue::class);
        $cid = (string) $this->usd->id;
        $queue->enqueue((string) $a->id, $cid, 5.0, 2, 'netA', 'dev1');
        $queue->enqueue((string) $b->id, $cid, 5.0, 2, 'netA', 'dev2'); // misma red que a
        $this->assertSame(0, app(TriviaPvpMatcher::class)->matchBucket($cid, 5.0, 2));

        // c comparte dispositivo con a, pero no red ni dispositivo con b: solo b y c pueden sentarse juntos.
        $queue->enqueue((string) $c->id, $cid, 5.0, 2, 'netC', 'dev1');
        $this->assertSame(1, app(TriviaPvpMatcher::class)->matchBucket($cid, 5.0, 2));
        $this->assertSame('searching', $this->tickets()->where('user_id', $a->id)->value('status'), 'a no se sienta con nadie de su red ni dispositivo');
        $this->assertSame('matched', $this->tickets()->where('user_id', $c->id)->value('status'));
    }

    public function test_queueing_rejects_disabled_invalid_options_and_keeps_one_open_ticket() : void
    {
        $queue = app(TriviaPvpQueue::class);
        $user = $this->player(100);
        $cid = (string) $this->usd->id;

        $this->assertSame('invalid_option', $queue->enqueue((string) $user->id, $cid, 7.0, 2, null, null)['code']);
        $this->assertSame('invalid_option', $queue->enqueue((string) $user->id, $cid, 5.0, 4, null, null)['code']);

        $this->assertTrue($queue->enqueue((string) $user->id, $cid, 5.0, 2, null, null)['ok']);
        $this->assertTrue($queue->enqueue((string) $user->id, $cid, 10.0, 3, null, null)['ok'], 'buscar otra mesa reemplaza la búsqueda anterior');
        $this->assertSame(1, $this->tickets()->where('status', 'searching')->count());
        $this->assertSame(1, $this->tickets()->where('status', 'cancelled')->count());

        config(['trivia.pvp.enabled' => false]);
        $this->assertSame('disabled', $queue->enqueue((string) $user->id, $cid, 5.0, 2, null, null)['code']);
    }

    public function test_the_http_flow_searches_reports_status_and_cancels() : void
    {
        $role = Role::where('name', 'player')->where('guard_name', 'web')->first();
        if (! $role) {
            $role = new Role(['name' => 'player', 'guard_name' => 'web', 'prefix' => 'PLAYER', 'type' => 'web', 'status' => true]);
            $role->id = (string) BaseModel::generateSnowflakeId();
            $role->save();
        }
        $user = $this->player(100);
        $user->assignRole('player');
        $cid = (string) $this->usd->id;

        $this->actingAs($user)->postJson('/trivia-game/pvp/queue', ['currency_id' => $cid, 'entry' => 7, 'size' => 2])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_option');

        $this->actingAs($user)->postJson('/trivia-game/pvp/queue', ['currency_id' => $cid, 'entry' => 5, 'size' => 2])
            ->assertOk()->assertJsonPath('status.status', 'searching')->assertJsonPath('status.size', 2);
        Queue::assertPushed(\App\Jobs\Games\Trivia\TriviaPvpMatchJob::class);

        $this->actingAs($user)->getJson('/trivia-game/pvp/status')->assertOk()->assertJsonPath('status.status', 'searching');
        $this->actingAs($user)->deleteJson('/trivia-game/pvp/queue')->assertOk();
        $this->actingAs($user)->getJson('/trivia-game/pvp/status')->assertOk()->assertJsonPath('status.status', 'cancelled');
    }

    public function test_the_metrics_report_fill_rate_wait_and_house_take_without_identities() : void
    {
        [$a, $b] = [$this->player(100), $this->player(100)];
        $this->search($a);
        $this->search($b);
        app(TriviaPvpMatcher::class)->matchBucket((string) $this->usd->id, 5.0, 2);
        $gameId = (string) $this->tickets()->first()->game_id;
        foreach ([[$a, 1], [$b, 0]] as [$user, $correct]) {
            TriviaScore::updateOrCreate(['game_id' => $gameId, 'player_id' => (string) $user->id], [
                'final_score' => 100 + $correct * 800, 'correct_answers' => $correct, 'wrong_answers' => 1 - $correct,
                'average_response_time_ms' => 2000, 'max_streak' => $correct, 'total_questions' => 1,
            ]);
        }
        app(GameEngineService::class)->finishGame($gameId);
        $this->search($this->player(100)); // uno que sigue buscando

        $report = app(\App\Domains\Games\Trivia\Services\TriviaPvpMetricsService::class)->report(now()->subDay(), now()->addDay());

        $this->assertSame(1, $report['searching_now']);
        $this->assertSame(2, $report['tickets']['matched']);
        $this->assertSame(100.0, $report['tickets']['fill_pct']);
        $this->assertSame([['size' => 2, 'players' => 2, 'tables' => 1]], $report['by_size']);
        $this->assertSame([['currency' => 'USD', 'tables' => 1, 'collected' => 10.0, 'paid_out' => 9.0, 'house' => 1.0]], $report['money']);
        $this->assertStringNotContainsString((string) $a->id, json_encode($report));
    }

    public function test_the_preview_matches_the_example_five_times_ten_pays_forty_five() : void
    {
        $preview = app(TriviaPvpOptions::class)->preview(5.0, 10);

        $this->assertSame(50.0, $preview['pot']);
        $this->assertSame(5.0, $preview['rake']);
        $this->assertSame(45.0, $preview['prizes'][0]['amount']);
        $this->assertSame(9, $preview['opponents']);
    }

    public function test_the_split_is_normalised_and_defaults_to_winner_takes_all() : void
    {
        $options = app(TriviaPvpOptions::class);

        $this->assertSame([['rank' => 1, 'percent' => 0.7], ['rank' => 2, 'percent' => 0.3]], $options->payoutSplit(3));
        $this->assertSame([['rank' => 1, 'percent' => 1.0]], $options->payoutSplit(7), 'sin configuración: el ganador se lleva todo');
    }

    public function test_two_players_are_matched_charged_and_the_winner_collects_the_pot_minus_rake() : void
    {
        [$a, $b] = [$this->player(100), $this->player(100)];
        $this->search($a);
        $this->search($b);

        $this->assertSame(1, app(TriviaPvpMatcher::class)->matchBucket((string) $this->usd->id, 5.0, 2));

        $tickets = $this->tickets()->get();
        $this->assertCount(2, $tickets);
        $this->assertSame(['matched'], $tickets->pluck('status')->unique()->values()->all());
        $gameId = (string) $tickets->first()->game_id;
        $this->assertNotSame('', $gameId);
        $this->assertSame(95.0, $this->balance($a));
        $this->assertSame(95.0, $this->balance($b));

        $room = TriviaRoom::findOrFail($tickets->first()->room_id);
        $this->assertSame('pool', $room->prize_model);
        $this->assertTrue($room->settings['pvp']);
        $this->assertEquals(10.0, (float) $room->platform_rake_percent);

        // «a» gana: el pozo (10) menos la comisión (1) = 9 para el ganador, y nada más.
        foreach ([[$a, 900, 1], [$b, 100, 0]] as [$user, $points, $correct]) {
            TriviaScore::updateOrCreate(['game_id' => $gameId, 'player_id' => (string) $user->id], [
                'final_score' => $points, 'correct_answers' => $correct, 'wrong_answers' => 1 - $correct,
                'average_response_time_ms' => 2000, 'max_streak' => $correct, 'total_questions' => 1,
            ]);
        }
        app(GameEngineService::class)->finishGame($gameId);

        $this->assertSame(104.0, $this->balance($a), '95 + 9 de premio');
        $this->assertSame(95.0, $this->balance($b));
    }

    public function test_two_players_cannot_share_more_tables_than_the_daily_cap() : void
    {
        config(['trivia.pvp.max_repeat_pairing_24h' => 1]);
        [$a, $b] = [$this->player(500), $this->player(500)];
        $cid = (string) $this->usd->id;

        $this->search($a);
        $this->search($b);
        $this->assertSame(1, app(TriviaPvpMatcher::class)->matchBucket($cid, 5.0, 2));

        $this->search($a);
        $this->search($b);
        $this->assertSame(0, app(TriviaPvpMatcher::class)->matchBucket($cid, 5.0, 2), 'ya compartieron una mesa hoy');
    }

    private function balance(User $user) : float
    {
        return (float) Wallet::where('user_id', $user->id)->value('balance');
    }

    private function player(float $balance) : User
    {
        $user = User::factory()->create();
        Wallet::create(['user_id' => $user->id, 'currency_id' => $this->usd->id, 'balance' => $balance, 'bonus_balance' => 0, 'status' => 'ACTIVE']);

        return $user;
    }

    private function search(User $user, float $entry = 5.0, int $size = 2) : void
    {
        $result = app(TriviaPvpQueue::class)->enqueue((string) $user->id, (string) $this->usd->id, $entry, $size, 'net' . $user->id, 'dev' . $user->id);
        $this->assertTrue($result['ok'], json_encode($result));
    }

    private function tickets() : \Illuminate\Database\Query\Builder
    {
        return DB::connection('pgsql_trivia')->table('trivia_pvp_tickets');
    }
}
