<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Actions\JoinRoomAction;
use App\Domains\Games\Trivia\Actions\StartGameAction;
use App\Domains\Games\Trivia\Contracts\GameStateRepositoryInterface;
use App\Domains\Games\Trivia\Models\TriviaGame;
use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Services\TriviaGameWatchdog;
use App\Jobs\Games\Trivia\AdvanceTriviaQuestion;
use App\Jobs\Games\Trivia\BroadcastTriviaQuestionResults;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

/** El vigilante retoma partidas paradas por un job perdido o por perder el estado de Redis. */
class TriviaGameWatchdogTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    private string $gameId;

    private TriviaRoom $room;

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
        // Los jobs del ciclo no corren solos: es justo el escenario de un job perdido.
        Queue::fake();

        $this->room = TriviaRoom::create([
            'code' => 'WD' . strtoupper(Str::random(4)), 'title' => 'Vigilante', 'host_id' => '1', 'status' => 'waiting',
            'max_players' => 10, 'question_count' => 2, 'time_per_question' => 15,
        ]);
        foreach ([1, 2] as $n) {
            TriviaQuestion::create(['question_text' => "P{$n}", 'options' => ['A', 'B', 'C', 'D'], 'correct_option_index' => 0, 'time_limit_seconds' => 15, 'is_active' => true]);
        }
        foreach ([1, 2] as $n) {
            app(JoinRoomAction::class)->execute((string) $this->room->id, (string) User::factory()->create()->id, "Jugador {$n}");
        }

        $this->gameId = app(StartGameAction::class)->execute((string) $this->room->id, null, [])->gameId;
    }

    public function test_it_closes_a_question_whose_close_job_was_lost_and_then_advances() : void
    {
        $states = app(GameStateRepositoryInterface::class);
        $first = $states->getCurrentQuestion($this->gameId);

        // La pregunta venció hace un minuto y nadie la cerró.
        $first['server_timestamp_ms'] = (microtime(true) - 60) * 1000;
        $states->saveCurrentQuestion($this->gameId, $first);

        $this->assertSame(1, app(TriviaGameWatchdog::class)->sweep()['closed']);
        $this->assertNotEmpty($states->getCurrentQuestion($this->gameId)['closed_at_ms']);

        // Se reveló hace un minuto y el job de avance también se perdió.
        $closed = $states->getCurrentQuestion($this->gameId);
        $closed['closed_at_ms'] = (microtime(true) - 60) * 1000;
        $states->saveCurrentQuestion($this->gameId, $closed);

        $this->assertSame(1, app(TriviaGameWatchdog::class)->sweep()['advanced']);
        $second = $states->getCurrentQuestion($this->gameId);
        $this->assertNotSame((string) ($first['question_id'] ?? $first['id']), (string) ($second['question_id'] ?? $second['id']));
        $this->assertEmpty($second['closed_at_ms'] ?? null);
    }

    public function test_it_finishes_with_the_database_scores_when_redis_lost_the_state() : void
    {
        app(GameStateRepositoryInterface::class)->deleteState($this->gameId);

        // Recién empezada: se espera un margen antes de darla por perdida.
        $this->assertSame(0, app(TriviaGameWatchdog::class)->sweep()['recovered']);

        TriviaGame::whereKey($this->gameId)->update(['started_at' => now()->subMinutes(10)]);
        $this->assertSame(1, app(TriviaGameWatchdog::class)->sweep()['recovered']);

        $this->assertSame('finished', DB::connection('pgsql_trivia')->table('trivia_games')->where('id', $this->gameId)->value('status'));
        $this->assertSame('closed', DB::connection('pgsql_trivia')->table('trivia_rooms')->where('id', (string) $this->room->id)->value('status'));
    }

    public function test_it_leaves_alone_a_question_that_is_still_within_its_time() : void
    {
        $this->assertSame(['closed' => 0, 'advanced' => 0, 'recovered' => 0, 'errors' => 0], app(TriviaGameWatchdog::class)->sweep());
    }

    public function test_the_command_runs_the_watchdog() : void
    {
        $this->artisan('trivia:recover-stuck-games')->assertExitCode(0);
        $this->assertSame(0, Artisan::call('trivia:recover-stuck-games'));
    }

    public function test_the_cycle_jobs_can_use_their_own_queue() : void
    {
        $this->assertNull((new AdvanceTriviaQuestion($this->gameId, '1'))->queue);

        config(['trivia.queue' => 'trivia']);

        $this->assertSame('trivia', (new AdvanceTriviaQuestion($this->gameId, '1'))->queue);
        $this->assertSame('trivia', (new BroadcastTriviaQuestionResults($this->gameId, '1', 0))->queue);
    }
}
