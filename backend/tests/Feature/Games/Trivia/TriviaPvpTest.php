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
use App\Domains\Games\Trivia\Services\TriviaPvpSettings;
use App\Domains\Games\Trivia\Services\TriviaPvpTableService;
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

    public function test_a_challenge_by_code_seats_only_the_friends_who_join_it() : void
    {
        [$host, $friend, $stranger] = [$this->player(100), $this->player(100), $this->player(100)];
        $queue = app(TriviaPvpQueue::class);
        $cid = (string) $this->usd->id;

        // Misma red y dispositivo a propósito: entre amigos no se aplican las reglas anti-colusión del emparejamiento abierto.
        $created = $queue->createChallenge((string) $host->id, $cid, 5.0, 2, 'home', 'dev');
        $this->assertTrue($created['ok']);
        $this->assertSame(6, strlen($created['code']));

        $this->search($stranger); // busca partida abierta del mismo bucket: nunca se mezcla con el reto
        $this->assertSame(0, app(TriviaPvpMatcher::class)->matchBucket($cid, 5.0, 2));
        $this->assertSame([], app(TriviaPvpMatcher::class)->readyChallenges());

        $this->assertSame('own_challenge', $queue->joinChallenge((string) $host->id, $created['code'], 'home', 'dev')['code']);
        $this->assertSame('challenge_not_found', $queue->joinChallenge((string) $friend->id, 'ZZZZZZ', 'home', 'dev')['code']);
        $this->assertTrue($queue->joinChallenge((string) $friend->id, strtolower($created['code']), 'home', 'dev')['ok']);
        $this->assertSame('challenge_full', $queue->joinChallenge((string) $stranger->id, $created['code'], 'x', 'y')['code']);

        $this->assertSame([$created['code']], app(TriviaPvpMatcher::class)->readyChallenges());
        $this->assertTrue(app(TriviaPvpMatcher::class)->matchChallenge($created['code']));

        $this->assertSame('matched', $this->tickets()->where('user_id', $host->id)->value('status'));
        $this->assertSame('matched', $this->tickets()->where('user_id', $friend->id)->value('status'));
        $this->assertSame('searching', $this->tickets()->where('user_id', $stranger->id)->value('status'));
        $this->assertSame(95.0, $this->balance($friend));
        $room = TriviaRoom::findOrFail($this->tickets()->where('user_id', $host->id)->value('room_id'));
        $this->assertTrue($room->settings['pvp_challenge']);
    }

    public function test_a_claim_only_expires_from_when_it_was_claimed_not_from_when_the_ticket_was_created() : void
    {
        $a = $this->player(100);
        $this->search($a);
        // Un reto viejo (creado hace 5 minutos) que acaba de reclamarse: no debe liberarse mientras se arma su mesa.
        $this->tickets()->update(['status' => 'matching', 'created_at' => now()->subMinutes(5), 'claimed_at' => now()]);

        $this->assertSame(0, app(TriviaPvpQueue::class)->releaseStuckMatching());
        $this->assertSame('matching', $this->tickets()->value('status'));

        $this->tickets()->update(['claimed_at' => now()->subMinutes(5)]);
        $this->assertSame(1, app(TriviaPvpQueue::class)->releaseStuckMatching());
        $this->assertSame('searching', $this->tickets()->value('status'));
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

    public function test_a_player_who_stops_answering_still_pays_and_the_pot_goes_to_those_who_score() : void
    {
        $players = [$this->player(100), $this->player(100), $this->player(100)];
        foreach ($players as $p) {
            $this->search($p, 5.0, 3);
        }
        app(TriviaPvpMatcher::class)->matchBucket((string) $this->usd->id, 5.0, 3);
        $gameId = (string) $this->tickets()->first()->game_id;

        // El tercero se desconectó: sin respuestas. Los otros dos puntúan.
        foreach ([[$players[0], 900, 2000], [$players[1], 400, 3000]] as [$user, $points, $avgMs]) {
            TriviaScore::updateOrCreate(['game_id' => $gameId, 'player_id' => (string) $user->id], [
                'final_score' => $points, 'correct_answers' => 1, 'wrong_answers' => 0,
                'average_response_time_ms' => $avgMs, 'max_streak' => 1, 'total_questions' => 1,
            ]);
        }
        app(GameEngineService::class)->finishGame($gameId);

        $this->assertEqualsWithDelta(95.0, $this->balance($players[2]), 0.001, 'quien no responde pierde su entrada');
        $this->assertEqualsWithDelta(100 - 5 + 9.45, $this->balance($players[0]), 0.001);
        $this->assertEqualsWithDelta(100 - 5 + 4.05, $this->balance($players[1]), 0.001);
    }

    public function test_a_table_left_half_done_is_refunded_or_adopted_by_the_sweep() : void
    {
        [$a, $b] = [$this->player(100), $this->player(100)];
        $this->search($a);
        $this->search($b);
        app(TriviaPvpMatcher::class)->matchBucket((string) $this->usd->id, 5.0, 2);
        $roomId = (string) $this->tickets()->value('room_id');
        $gameId = (string) $this->tickets()->value('game_id');
        $this->assertSame(95.0, $this->balance($a));

        // La partida sí empezó pero el proceso murió antes de marcar los tickets: se adoptan como emparejados.
        $this->tickets()->update(['status' => 'matching', 'game_id' => null, 'matched_at' => null, 'claimed_at' => now()->subMinutes(10)]);
        $this->assertSame(1, app(TriviaPvpTableService::class)->recoverStuck());
        $this->assertSame(['matched'], $this->tickets()->pluck('status')->unique()->values()->all());
        $this->assertSame($gameId, (string) $this->tickets()->value('game_id'));

        // La sala quedó sin empezar con las entradas cobradas: se cancela, se reembolsa y los tickets fallan.
        TriviaRoom::whereKey($roomId)->update(['status' => 'waiting']);
        $this->tickets()->update(['status' => 'matching', 'game_id' => null, 'claimed_at' => now()->subMinutes(10)]);
        $this->assertSame(1, app(TriviaPvpTableService::class)->recoverStuck());
        $this->assertSame(['failed'], $this->tickets()->pluck('status')->unique()->values()->all());
        $this->assertSame(100.0, $this->balance($a));
        $this->assertSame(100.0, $this->balance($b));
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

    public function test_cancelling_a_challenge_as_its_creator_closes_it_for_everyone() : void
    {
        [$host, $friend] = [$this->player(100), $this->player(100)];
        $queue = app(TriviaPvpQueue::class);
        $created = $queue->createChallenge((string) $host->id, (string) $this->usd->id, 5.0, 3, null, null);
        $queue->joinChallenge((string) $friend->id, $created['code'], null, null);

        $status = $queue->statusFor((string) $friend->id);
        $this->assertSame($created['code'], $status['challenge_code']);
        $this->assertSame(2, $status['joined']);

        $queue->cancel((string) $friend->id); // un amigo que se va no cierra el reto
        $this->assertSame('searching', $this->tickets()->where('user_id', $host->id)->value('status'));

        $queue->joinChallenge((string) $friend->id, $created['code'], null, null);
        $queue->cancel((string) $host->id); // el creador sí
        $this->assertSame(0, $this->tickets()->where('status', 'searching')->count());
    }

    public function test_changing_the_money_terms_expires_the_open_searches_but_not_cosmetic_changes() : void
    {
        $a = $this->player(100);
        $this->search($a);
        $settings = app(TriviaPvpSettings::class);
        $base = ['enabled' => true, 'legal_confirmed' => true, 'rake_percent' => 10, 'sizes' => [2, 3, 10], 'entries' => ['USD' => [5, 10]], 'payouts' => ['2' => [100], '3' => [70, 30], '10' => [100]], 'questions' => 7, 'seconds_per_question' => 15];

        $settings->save($base, '1'); // mismas condiciones que la configuración: la búsqueda sigue abierta
        $this->assertSame('searching', $this->tickets()->value('status'));

        $settings->save(['questions' => 9] + $base, '1'); // preguntas por partida no cambian lo que se paga
        $this->assertSame('searching', $this->tickets()->value('status'));

        $settings->save(['rake_percent' => 20] + $base, '1'); // la comisión sí: quien buscó aceptó otra
        $this->assertSame('expired', $this->tickets()->value('status'));
        $this->assertSame(100.0, $this->balance($a));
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

    public function test_repeated_searches_in_one_bucket_do_not_flood_the_queue_with_match_jobs() : void
    {
        $role = Role::where('name', 'player')->where('guard_name', 'web')->first();
        if (! $role) {
            $role = new Role(['name' => 'player', 'guard_name' => 'web', 'prefix' => 'PLAYER', 'type' => 'web', 'status' => true]);
            $role->id = (string) BaseModel::generateSnowflakeId();
            $role->save();
        }
        $cid = (string) $this->usd->id;
        foreach (range(1, 5) as $i) {
            $p = $this->player(100);
            $p->assignRole('player');
            $this->actingAs($p)->postJson('/trivia-game/pvp/queue', ['currency_id' => $cid, 'entry' => 5, 'size' => 10])->assertOk();
        }

        // 5 jugadores en el mismo bucket: los intentos de emparejar se comparten (1 inmediato + 4 diferidos), no 25.
        Queue::assertPushed(\App\Jobs\Games\Trivia\TriviaPvpMatchJob::class, 5);
    }

    public function test_the_challenge_endpoints_create_join_and_report_progress() : void
    {
        $role = Role::where('name', 'player')->where('guard_name', 'web')->first();
        if (! $role) {
            $role = new Role(['name' => 'player', 'guard_name' => 'web', 'prefix' => 'PLAYER', 'type' => 'web', 'status' => true]);
            $role->id = (string) BaseModel::generateSnowflakeId();
            $role->save();
        }
        [$host, $friend] = [$this->player(100), $this->player(100)];
        $host->assignRole('player');
        $friend->assignRole('player');
        $cid = (string) $this->usd->id;

        $code = $this->actingAs($host)->postJson('/trivia-game/pvp/challenge', ['currency_id' => $cid, 'entry' => 5, 'size' => 3])
            ->assertOk()->assertJsonPath('status.joined', 1)->json('status.challenge_code');

        $this->actingAs($friend)->postJson('/trivia-game/pvp/challenge/join', ['code' => 'NOEXISTE'])->assertStatus(422)->assertJsonPath('code', 'challenge_not_found');
        $this->actingAs($friend)->postJson('/trivia-game/pvp/challenge/join', ['code' => $code])->assertOk()->assertJsonPath('status.joined', 2);
        $this->actingAs($host)->getJson('/trivia-game/pvp/status')->assertJsonPath('status.joined', 2);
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

    public function test_the_players_are_notified_when_the_table_starts_and_ratings_are_updated_at_the_end() : void
    {
        [$a, $b] = [$this->player(100), $this->player(100)];
        $this->search($a);
        $this->search($b);
        app(TriviaPvpMatcher::class)->matchBucket((string) $this->usd->id, 5.0, 2);
        $gameId = (string) $this->tickets()->first()->game_id;

        $this->assertSame(1, DB::table('notifications')->where('user_id', $a->id)->where('type', 'TRIVIA_PVP_MATCHED')->count());
        $this->assertSame(1, DB::table('notifications')->where('user_id', $b->id)->where('type', 'TRIVIA_PVP_MATCHED')->count());

        foreach ([[$a, 1], [$b, 0]] as $position => [$user, $correct]) {
            TriviaScore::updateOrCreate(['game_id' => $gameId, 'player_id' => (string) $user->id], [
                'final_score' => 100 + $correct * 800, 'correct_answers' => $correct, 'wrong_answers' => 1 - $correct,
                'average_response_time_ms' => 2000, 'max_streak' => $correct, 'total_questions' => 1,
            ]);
        }
        app(GameEngineService::class)->finishGame($gameId);
        (new \App\Jobs\Games\Trivia\FinalizeTriviaGame($gameId, (string) TriviaRoom::query()->whereIn('id', fn ($q) => $q->select('room_id')->from('trivia_games')->where('id', $gameId))->value('id')))->handle(
            app(\App\Domains\Games\Trivia\Services\SkillRatingService::class),
            app(\App\Services\Games\GameCompletionService::class),
            app(\App\Services\User\UserLevelService::class),
        );

        $ratingA = (int) DB::connection('pgsql_trivia')->table('trivia_skill_ratings')->where('user_id', $a->id)->value('rating');
        $ratingB = (int) DB::connection('pgsql_trivia')->table('trivia_skill_ratings')->where('user_id', $b->id)->value('rating');
        $this->assertGreaterThan($ratingB, $ratingA, 'el ganador de una partida PvP sube de rating por encima del perdedor');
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
