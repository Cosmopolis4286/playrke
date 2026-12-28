<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Services\TriviaPracticeService;
use App\Models\BaseModel;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/** Práctica contra bots: todo lo decide el servidor, los bots son estables y no se toca nada de las salas en vivo. */
class TriviaPracticeTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    private TriviaPracticeService $practice;

    private string $user;

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
        CarbonImmutable::setTestNow('2027-02-10 12:00:00');
        config(['trivia.practice.questions' => 3, 'trivia.practice.seconds_per_question' => 15]);
        $this->practice = new TriviaPracticeService;
        $this->user = (string) User::factory()->create()->id;

        foreach (range(1, 8) as $i) {
            TriviaQuestion::create(['question_text' => "Pregunta {$i}", 'options' => ['A', 'B', 'C', 'D'], 'correct_option_index' => 1, 'time_limit_seconds' => 15, 'is_active' => true, 'difficulty' => ['easy', 'medium', 'hard'][$i % 3], 'explanation' => "Porque {$i}"]);
        }
    }

    protected function tearDown() : void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_a_full_run_gives_results_bots_and_standings_and_never_leaks_the_answer_before() : void
    {
        $this->assertNotNull($this->practice->start($this->user, 'medium'));

        for ($i = 0; $i < 3; $i++) {
            $q = $this->practice->begin($this->user);
            $this->assertArrayNotHasKey('correct_option_index', $q);
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(3));

            $r = $this->practice->answer($this->user, $q['id'], 1);
            $this->assertTrue($r['is_correct']);
            $this->assertSame(1400, $r['points']);
            $this->assertCount(3, $r['bots']);
            $this->assertCount(4, $r['standings']);
            $this->assertSame($i === 2, $r['finished']);
            $this->assertSame($i === 2, $r['position'] !== null);
        }

        $state = $this->practice->state($this->user);
        $this->assertSame('finished', $state['status']);
        $this->assertSame(4200, $state['summary']['score']);
        $this->assertCount(4, $state['standings']);
        $this->assertNull($this->practice->begin($this->user), 'terminada: no hay más preguntas');
    }

    public function test_bots_are_deterministic_so_reloading_cannot_change_what_they_did() : void
    {
        $this->practice->start($this->user, 'hard');
        $q = $this->practice->begin($this->user);
        $r = $this->practice->answer($this->user, $q['id'], 1);

        $again = $this->practice->state($this->user)['standings'];
        $this->assertEquals($r['standings'], $again);
    }

    public function test_harder_levels_make_the_bots_score_more() : void
    {
        // Con pocas preguntas el azar domina: se promedian varias partidas completas por nivel.
        config(['trivia.practice.questions' => 8, 'trivia.practice.max_per_day' => 100, 'trivia.practice.no_repeat_runs' => 0]);
        $totals = ['easy' => 0, 'hard' => 0];

        foreach (['easy', 'hard'] as $level) {
            for ($run = 0; $run < 6; $run++) {
                $this->practice->start($this->user, $level);
                for ($i = 0; $i < 8; $i++) {
                    $q = $this->practice->begin($this->user);
                    $this->practice->answer($this->user, $q['id'], 0);
                }
                $totals[$level] += array_sum(array_map(fn ($s) => $s['is_you'] ? 0 : $s['score'], $this->practice->state($this->user)['standings']));
            }
        }

        $this->assertGreaterThan($totals['easy'] * 1.15, $totals['hard']);
    }

    public function test_it_does_not_touch_the_live_game_tables_and_respects_the_switch() : void
    {
        $this->practice->start($this->user, 'medium');
        $q = $this->practice->begin($this->user);
        $this->practice->answer($this->user, $q['id'], 1);

        $this->assertSame(0, DB::connection('pgsql_trivia')->table('trivia_answers')->count());
        $this->assertSame(0, DB::connection('pgsql_trivia')->table('trivia_scores')->count());

        config(['trivia.practice.enabled' => false]);
        $this->assertSame('disabled', $this->practice->state($this->user)['reason']);
        $this->assertNull($this->practice->start($this->user, 'easy'));
    }

    public function test_late_answers_and_stale_questions_are_rejected_and_leaving_counts_as_unanswered() : void
    {
        $this->practice->start($this->user, 'easy');
        $q = $this->practice->begin($this->user);
        $this->assertNull($this->practice->answer($this->user, 'otra', 1));

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(10));
        $state = $this->practice->state($this->user);
        $this->assertSame('between', $state['status']);
        $this->assertSame(1, $state['answered']);
        $this->assertNull($this->practice->answer($this->user, $q['id'], 1), 'esa pregunta ya se cerró');
    }

    public function test_starting_again_discards_the_unfinished_run_and_the_daily_cap_applies() : void
    {
        $this->practice->start($this->user, 'easy');
        $this->practice->start($this->user, 'hard');
        $this->assertSame(1, DB::connection('pgsql_trivia')->table('trivia_practice_runs')->whereNull('abandoned_at')->count());
        $this->assertSame(2, DB::connection('pgsql_trivia')->table('trivia_practice_runs')->count(), 'la descartada sigue contando para el tope');
        $this->assertSame('hard', $this->practice->state($this->user)['level']);

        config(['trivia.practice.max_per_day' => 2]);
        $this->assertNull($this->practice->start($this->user, 'easy'));
        $this->assertNull($this->practice->start($this->user, 'imposible'));
    }

    public function test_the_http_flow_works_for_a_player() : void
    {
        $role = Role::where('name', 'player')->where('guard_name', 'web')->first();
        if (! $role) {
            $role = new Role(['name' => 'player', 'guard_name' => 'web', 'prefix' => 'PLAYER', 'type' => 'web', 'status' => true]);
            $role->id = (string) BaseModel::generateSnowflakeId();
            $role->save();
        }
        $player = User::factory()->create();
        $player->assignRole('player');

        $this->actingAs($player)->get('/trivia-game/practice')->assertOk();
        $this->actingAs($player)->postJson('/trivia-game/practice/start', ['level' => 'nivel-falso'])->assertStatus(422);
        $this->actingAs($player)->postJson('/trivia-game/practice/start', ['level' => 'easy'])->assertOk();
        $q = $this->actingAs($player)->postJson('/trivia-game/practice/begin')->assertOk()->json('question');
        $this->actingAs($player)->postJson('/trivia-game/practice/answer', ['question_id' => $q['id'], 'selected_option_index' => 1])->assertOk()->assertJsonStructure(['bots', 'standings']);
        $this->actingAs($player)->postJson('/trivia-game/practice/answer', ['question_id' => $q['id'], 'selected_option_index' => 1])->assertStatus(409);
    }
}
