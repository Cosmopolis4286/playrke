<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Actions\JoinRoomAction;
use App\Domains\Games\Trivia\Actions\StartGameAction;
use App\Domains\Games\Trivia\Contracts\GameStateRepositoryInterface;
use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Services\GameEngineService;
use App\Domains\Games\Trivia\Services\TriviaFinalResultsWriter;
use App\Events\Games\Trivia\TriviaGameFinished;
use App\Jobs\Games\Trivia\AdvanceTriviaQuestion;
use App\Jobs\Games\Trivia\FinalizeTriviaGame;
use App\Models\GameParticipation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

/** El cierre de una partida es rápido y reanudable: puntajes en lote, ratings/XP aparte e idempotentes. */
class TriviaFinishRobustnessTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    private string $gameId;

    /** @var list<User> */
    private array $players = [];

    private TriviaRoom $room;

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
        Cache::flush();
        Queue::fake();

        $this->room = TriviaRoom::create([
            'code' => 'FR' . strtoupper(Str::random(4)), 'title' => 'Cierre', 'host_id' => '1', 'status' => 'waiting',
            'max_players' => 10, 'question_count' => 1, 'time_per_question' => 15,
        ]);
        TriviaQuestion::create(['question_text' => 'P1', 'options' => ['A', 'B'], 'correct_option_index' => 0, 'time_limit_seconds' => 15, 'is_active' => true]);
        foreach ([1, 2, 3] as $n) {
            $user = User::factory()->create();
            $this->players[] = $user;
            app(JoinRoomAction::class)->execute((string) $this->room->id, (string) $user->id, "Jugador {$n}");
        }

        $this->gameId = app(StartGameAction::class)->execute((string) $this->room->id, null, [])->gameId;
    }

    public function test_a_close_that_died_before_announcing_is_completed_by_the_recovery_path() : void
    {
        $this->seedScores([300, 200, 100]);
        $engine = app(GameEngineService::class);
        $engine->finishGame($this->gameId);

        // El cierre confirmó la BD pero Redis perdió el estado terminado.
        app(GameStateRepositoryInterface::class)->deleteState($this->gameId);
        Event::fake([TriviaGameFinished::class]);
        Queue::fake();

        $engine->finishGameFromDatabase($this->gameId);

        Event::assertDispatched(TriviaGameFinished::class);
        Queue::assertPushed(FinalizeTriviaGame::class, 1);
    }

    public function test_finishing_saves_scores_and_participants_in_batch_and_queues_the_slow_part() : void
    {
        Event::fake([TriviaGameFinished::class]);
        $this->seedScores([300, 200, 100]);

        app(GameEngineService::class)->finishGame($this->gameId);

        $scores = DB::connection('pgsql_trivia')->table('trivia_scores')->where('game_id', $this->gameId)->orderBy('position')->get();
        $this->assertSame([1, 2, 3], $scores->pluck('position')->map(fn ($p) => (int) $p)->all());
        $this->assertTrue((bool) $scores[0]->is_winner);
        $this->assertFalse((bool) $scores[1]->is_winner);

        $rank = DB::connection('pgsql_trivia')->table('trivia_participants')->where('room_id', (string) $this->room->id)
            ->where('user_id', (string) $this->players[0]->id)->first();
        $this->assertSame(1, (int) $rank->final_rank);
        $this->assertSame(300, (int) $rank->total_score);

        Event::assertDispatched(TriviaGameFinished::class);
        Queue::assertPushed(FinalizeTriviaGame::class, 1);
        // Ratings y XP todavía no: los hace el job aparte.
        $this->assertSame(0, DB::connection('pgsql_trivia')->table('trivia_skill_ratings')->count());
    }

    public function test_the_advance_phase_has_time_to_finish_a_big_game() : void
    {
        $this->assertSame(AdvanceTriviaQuestion::ADVANCE_TIMEOUT, (new AdvanceTriviaQuestion($this->gameId, '1', AdvanceTriviaQuestion::PHASE_ADVANCE))->timeout);
        $this->assertSame(10, (new AdvanceTriviaQuestion($this->gameId, '1', AdvanceTriviaQuestion::PHASE_CLOSE))->timeout);
    }

    public function test_the_batch_writer_updates_every_player() : void
    {
        $ranks = [];
        foreach ($this->players as $i => $p) {
            $ranks[] = ['playerId' => (string) $p->id, 'position' => $i + 1, 'totalScore' => 10 - $i, 'correctAnswers' => 1, 'wrongAnswers' => 0, 'avgTimeMs' => 1500.4, 'maxStreak' => 1, 'totalQuestions' => 1, 'totalResponseTimeMs' => 1500];
        }
        $this->seedScores([1, 1, 1]);

        app(TriviaFinalResultsWriter::class)->write($this->gameId, (string) $this->room->id, $ranks);

        $this->assertSame([10, 9, 8], DB::connection('pgsql_trivia')->table('trivia_scores')->where('game_id', $this->gameId)->orderBy('position')->pluck('final_score')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(1500, (int) DB::connection('pgsql_trivia')->table('trivia_scores')->where('game_id', $this->gameId)->orderBy('position')->value('average_response_time_ms'));
    }

    public function test_the_finalize_job_is_idempotent_for_ratings_and_participations() : void
    {
        $this->seedScores([300, 200, 100]);
        app(GameEngineService::class)->finishGame($this->gameId);

        app()->call([new FinalizeTriviaGame($this->gameId, (string) $this->room->id), 'handle']);
        $ratings = DB::connection('pgsql_trivia')->table('trivia_skill_ratings')->pluck('rating', 'user_id')->all();
        $this->assertCount(3, $ratings);
        $this->assertSame(3, GameParticipation::where(['game' => GameParticipation::GAME_TRIVIA, 'room_id' => (string) $this->room->id])->count());

        // Un segundo paso (reintento o cierre por recuperación) no suma de nuevo.
        app()->call([new FinalizeTriviaGame($this->gameId, (string) $this->room->id), 'handle']);
        $this->assertSame($ratings, DB::connection('pgsql_trivia')->table('trivia_skill_ratings')->pluck('rating', 'user_id')->all());
        $this->assertSame(3, GameParticipation::where(['game' => GameParticipation::GAME_TRIVIA, 'room_id' => (string) $this->room->id])->count());
    }

    public function test_the_state_update_keeps_the_other_fields() : void
    {
        $states = app(GameStateRepositoryInterface::class);
        $before = $states->getState($this->gameId);

        $states->updateField($this->gameId, 'metadata', array_merge($before->metadata, ['marca' => 'x']));

        $after = $states->getState($this->gameId);
        $this->assertSame('x', $after->metadata['marca']);
        $this->assertSame($before->playerIds, $after->playerIds);
        $this->assertSame($before->currentQuestionIndex, $after->currentQuestionIndex);
    }

    /** @param list<int> $points un puntaje por jugador, en el orden de inscripción */
    private function seedScores(array $points) : void
    {
        foreach ($this->players as $i => $player) {
            DB::connection('pgsql_trivia')->table('trivia_scores')->updateOrInsert(
                ['game_id' => $this->gameId, 'player_id' => (string) $player->id],
                ['id' => 'sc' . Str::random(8) . $i, 'final_score' => $points[$i], 'correct_answers' => 1, 'wrong_answers' => 0, 'average_response_time_ms' => 1000 + $i, 'created_at' => now(), 'updated_at' => now()],
            );
        }
    }
}
