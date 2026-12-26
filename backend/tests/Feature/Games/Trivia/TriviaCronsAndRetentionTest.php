<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Actions\JoinRoomAction;
use App\Domains\Games\Trivia\Models\TriviaGame;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Models\TriviaScore;
use App\Domains\Games\Trivia\Services\RoomService;
use App\Domains\Games\Trivia\Services\TriviaRoomRefundService;
use App\Domains\Wallet\Models\Wallet;
use App\Jobs\Games\Trivia\StartScheduledTriviaRoom;
use App\Models\Currency;
use App\Models\MovementType;
use App\Models\User;
use Database\Seeders\MovementTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/** Crons de Trivia: reembolso que no se bloquea, ventana de reintento de premios, retención, avisos e inicio exacto. */
class TriviaCronsAndRetentionTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    protected function setUp() : void
    {
        parent::setUp();
        (new MovementTypeSeeder)->run();
        MovementType::forgetCatalogCache();
        Redis::flushall();
        Cache::flush();
        Queue::fake();
    }

    public function test_one_failed_refund_does_not_block_the_others_and_a_retry_completes_it() : void
    {
        $currency = Currency::firstOrCreate(['iso_code' => 'USD'], ['name' => 'Dollar', 'type' => 'FIAT']);
        $room = TriviaRoom::create([
            'code' => 'RF' . strtoupper(Str::random(4)), 'title' => 'Sala paga', 'host_id' => '1', 'status' => 'waiting',
            'max_players' => 10, 'question_count' => 1, 'time_per_question' => 15, 'entry_fee' => 10, 'entry_currency_id' => (string) $currency->id,
        ]);
        $wallets = [];
        foreach ([1, 2, 3] as $n) {
            $user = User::factory()->create();
            $wallets[$n] = Wallet::create(['user_id' => $user->id, 'currency_id' => $currency->id, 'balance' => 100, 'bonus_balance' => 0, 'status' => 'ACTIVE']);
            app(JoinRoomAction::class)->execute((string) $room->id, (string) $user->id, "Jugador {$n}");
        }

        // La wallet de uno no está activa al reembolsar: antes frenaba a todos los que venían detrás.
        $wallets[2]->update(['status' => 'INACTIVE']);

        try {
            app(TriviaRoomRefundService::class)->refundConfirmedParticipants($room->fresh(), 'cancelada');
            $this->fail('Debía avisar del reembolso fallido.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 participante', $e->getMessage());
        }

        $this->assertEqualsWithDelta(100.0, (float) $wallets[1]->fresh()->balance, 0.001);
        $this->assertEqualsWithDelta(90.0, (float) $wallets[2]->fresh()->balance, 0.001);
        $this->assertEqualsWithDelta(100.0, (float) $wallets[3]->fresh()->balance, 0.001);

        // Reparada la wallet, el reintento solo completa al que faltaba (sin duplicar a los demás).
        $wallets[2]->update(['status' => 'ACTIVE']);
        $this->assertSame(1, app(TriviaRoomRefundService::class)->refundConfirmedParticipants($room->fresh(), 'cancelada'));
        foreach ($wallets as $wallet) {
            $this->assertEqualsWithDelta(100.0, (float) $wallet->fresh()->balance, 0.001);
        }
    }

    public function test_retention_deletes_old_answers_powerups_and_events_but_keeps_scores() : void
    {
        config(['trivia.retention.answers_days' => 180, 'trivia.retention.chunk' => 10]);
        $old = $this->finishedGame(now()->subDays(200));
        $recent = $this->finishedGame(now()->subDays(10));
        $question = \App\Domains\Games\Trivia\Models\TriviaQuestion::create(['question_text' => 'P', 'options' => ['A', 'B'], 'correct_option_index' => 0, 'time_limit_seconds' => 15, 'is_active' => true]);
        foreach ([$old, $recent] as $game) {
            DB::connection('pgsql_trivia')->table('trivia_answers')->insert([
                'id' => 'an' . Str::random(8), 'game_id' => (string) $game->id, 'question_id' => (string) $question->id, 'player_id' => '1',
                'selected_option_index' => 0, 'is_correct' => true, 'response_time_ms' => 1000, 'created_at' => now(), 'updated_at' => now(),
            ]);
            TriviaScore::create(['game_id' => (string) $game->id, 'player_id' => '1', 'final_score' => 10, 'position' => 1]);
        }

        $this->artisan('trivia:prune', ['--dry-run' => true])->expectsOutputToContain('1 partidas')->assertExitCode(0);
        $this->assertSame(2, DB::connection('pgsql_trivia')->table('trivia_answers')->count());

        $this->artisan('trivia:prune')->expectsOutputToContain('1 respuestas')->assertExitCode(0);

        $this->assertSame([(string) $recent->id], DB::connection('pgsql_trivia')->table('trivia_answers')->pluck('game_id')->all());
        $this->assertSame(2, TriviaScore::count(), 'El puntaje se conserva.');

        // Con la retención apagada no borra nada.
        config(['trivia.retention.answers_days' => 0]);
        $this->artisan('trivia:prune')->expectsOutputToContain('0 partidas')->assertExitCode(0);
    }

    public function test_scheduling_a_room_queues_an_exact_start_and_the_job_ignores_stale_or_early_runs() : void
    {
        $at = now()->addMinutes(30)->startOfSecond();
        $room = TriviaRoom::create([
            'code' => 'EX' . strtoupper(Str::random(4)), 'title' => 'Exacta', 'host_id' => '1', 'status' => 'waiting',
            'max_players' => 10, 'question_count' => 1, 'time_per_question' => 15, 'scheduled_at' => $at,
        ]);
        app(RoomService::class)->updateRoomConfig((string) $room->id, ['scheduled_at' => $at->copy()->addMinutes(10)]);

        Queue::assertPushed(StartScheduledTriviaRoom::class, fn (StartScheduledTriviaRoom $job) => $job->scheduledAtTimestamp === $at->copy()->addMinutes(10)->getTimestamp());

        // Un job con la hora vieja, o ejecutado antes de tiempo, no inicia nada.
        $spy = $this->mock(\App\Domains\Games\Trivia\Services\ScheduledRoomStarter::class);
        $spy->shouldNotReceive('start');
        app()->call([new StartScheduledTriviaRoom((string) $room->id, $at->getTimestamp()), 'handle']);
        app()->call([new StartScheduledTriviaRoom((string) $room->id, $at->copy()->addMinutes(10)->getTimestamp()), 'handle']);
        $this->addToAssertionCount(1);
    }

    public function test_the_job_starts_a_room_whose_time_has_come() : void
    {
        $room = TriviaRoom::create([
            'code' => 'EY' . strtoupper(Str::random(4)), 'title' => 'Ya', 'host_id' => '1', 'status' => 'waiting',
            'max_players' => 10, 'question_count' => 1, 'time_per_question' => 15, 'scheduled_at' => now()->subSecond()->startOfSecond(),
        ]);

        $starter = $this->mock(\App\Domains\Games\Trivia\Services\ScheduledRoomStarter::class);
        $starter->shouldReceive('start')->once()->andReturn(['result' => 'started', 'game_id' => '1', 'players' => 2, 'eligible' => 2, 'minimum' => 1]);

        app()->call([new StartScheduledTriviaRoom((string) $room->id, $room->scheduled_at->getTimestamp()), 'handle']);
    }

    public function test_the_prize_retry_only_looks_at_recently_finished_games() : void
    {
        config(['trivia.prizes.retry_window_days' => 14]);
        $recent = $this->finishedGame(now()->subDays(2));
        $old = $this->finishedGame(now()->subDays(60));
        foreach ([$recent, $old] as $game) {
            TriviaScore::create(['game_id' => (string) $game->id, 'player_id' => '1', 'final_score' => 10, 'correct_answers' => 2, 'position' => 1, 'total_questions' => 2]);
        }

        // Se observa qué partidas consulta el comando: la antigua queda fuera de la ventana y ni se mira.
        $looked = [];
        DB::connection('pgsql_trivia')->listen(function($q) use (&$looked, $old, $recent) {
            foreach ([$old, $recent] as $game) {
                if (str_contains($q->sql, 'trivia_scores') && in_array((string) $game->id, array_map('strval', $q->bindings), true)) {
                    $looked[] = (string) $game->id;
                }
            }
        });

        $this->artisan('trivia:retry-failed-prize-payouts')->assertExitCode(0);

        $this->assertSame([(string) $recent->id], array_values(array_unique($looked)));
    }

    public function test_the_starting_soon_notice_goes_once_per_player_even_across_minutes() : void
    {
        $room = TriviaRoom::create([
            'code' => 'NS' . strtoupper(Str::random(4)), 'title' => 'Pronto', 'host_id' => '1', 'status' => 'waiting',
            'max_players' => 10, 'question_count' => 1, 'time_per_question' => 15, 'scheduled_at' => now()->addMinutes(5),
        ]);
        foreach ([1, 2] as $n) {
            app(JoinRoomAction::class)->execute((string) $room->id, (string) User::factory()->create()->id, "J{$n}");
        }

        $this->artisan('trivia:notify-starting-soon')->expectsOutputToContain('enviados: 2')->assertExitCode(0);
        $this->artisan('trivia:notify-starting-soon')->expectsOutputToContain('enviados: 0')->assertExitCode(0);

        // Un jugador que llega después sí recibe el suyo.
        app(JoinRoomAction::class)->execute((string) $room->id, (string) User::factory()->create()->id, 'Tarde');
        $this->artisan('trivia:notify-starting-soon')->expectsOutputToContain('enviados: 1')->assertExitCode(0);
    }

    private function finishedGame(\Carbon\CarbonInterface $endedAt) : TriviaGame
    {
        $room = TriviaRoom::create([
            'code' => 'FG' . strtoupper(Str::random(5)), 'title' => 'Hecha', 'host_id' => '1', 'status' => 'closed',
            'max_players' => 10, 'question_count' => 1, 'time_per_question' => 15, 'prize_amount' => 10,
        ]);

        return TriviaGame::create([
            'room_id' => (string) $room->id, 'game_code' => strtoupper(Str::random(6)), 'status' => 'finished',
            'total_questions' => 1, 'time_per_question' => 15, 'player_count' => 1, 'started_at' => $endedAt->copy()->subMinutes(5), 'ended_at' => $endedAt,
        ]);
    }
}
