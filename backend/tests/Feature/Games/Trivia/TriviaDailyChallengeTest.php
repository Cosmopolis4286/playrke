<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Services\TriviaDailyChallengeService;
use App\Models\BaseModel;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/** Reto diario: mismas preguntas para todos, tiempo medido por el servidor, un intento por día, racha y ranking. */
class TriviaDailyChallengeTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    private TriviaDailyChallengeService $daily;

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
        CarbonImmutable::setTestNow('2027-02-10 12:00:00');
        config(['trivia.daily.questions' => 3, 'trivia.daily.seconds_per_question' => 15]);
        $this->daily = new TriviaDailyChallengeService;

        foreach (['easy', 'easy', 'medium', 'medium', 'hard', 'hard'] as $i => $difficulty) {
            TriviaQuestion::create(['question_text' => "Pregunta {$i}", 'options' => ['A', 'B', 'C', 'D'], 'correct_option_index' => 1, 'time_limit_seconds' => 15, 'is_active' => true, 'difficulty' => $difficulty, 'explanation' => "Porque {$i}"]);
        }
    }

    protected function tearDown() : void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_a_full_attempt_scores_by_speed_reveals_the_answer_and_cannot_be_replayed() : void
    {
        $user = User::factory()->create();
        $id = (string) $user->id;
        $scores = [];

        for ($i = 0; $i < 3; $i++) {
            $q = $this->daily->begin($id);
            $this->assertSame($i + 1, $q['index']);
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(3));

            $result = $this->daily->answer($id, $q['id'], 1);
            $this->assertTrue($result['is_correct']);
            $this->assertSame(1, $result['correct_option_index']);
            $this->assertStringStartsWith('Porque', $result['explanation']);
            $scores[] = $result['points'];
            $this->assertSame($i === 2, $result['finished']);
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(60)); // leer la explicación no cuesta tiempo
        }

        $this->assertSame([1400, 1400, 1400], $scores); // 1000 + 500 × (1 − 3/15)
        $state = $this->daily->state($id);
        $this->assertSame('finished', $state['status']);
        $this->assertSame(4200, $state['summary']['score']);
        $this->assertSame(1, $state['my_rank']);
        $this->assertNull($this->daily->begin($id), 'un intento por día');
    }

    public function test_a_late_answer_counts_as_unanswered_and_a_wrong_or_stale_question_is_rejected() : void
    {
        $id = (string) User::factory()->create()->id;
        $q = $this->daily->begin($id);

        $this->assertNull($this->daily->answer($id, 'otra-pregunta', 1), 'solo la pregunta en curso');

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(20));
        $result = $this->daily->answer($id, $q['id'], 1);
        $this->assertFalse($result['is_correct']);
        $this->assertTrue($result['timed_out']);
        $this->assertSame(0, $result['points']);
        $this->assertNull($this->daily->answer($id, $q['id'], 1), 'no se responde dos veces');
    }

    public function test_everyone_gets_the_same_questions_and_the_correct_answer_is_never_sent_before_answering() : void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();

        $first = $this->daily->begin((string) $a->id);
        $this->assertSame($first['id'], $this->daily->begin((string) $b->id)['id']);
        $this->assertArrayNotHasKey('correct_option_index', $first);
        $this->assertArrayNotHasKey('explanation', $first);
        $this->assertSame(3, $first['total']);
        $this->assertSame(1, DB::connection('pgsql_trivia')->table('trivia_daily_challenges')->count(), 'un solo reto por día');
    }

    public function test_it_is_unavailable_without_enough_questions_or_when_switched_off() : void
    {
        $id = (string) User::factory()->create()->id;

        config(['trivia.daily.questions' => 50]);
        $this->assertSame('no_questions', $this->daily->state($id)['reason']);

        config(['trivia.daily.questions' => 3, 'trivia.daily.enabled' => false]);
        $this->assertSame('disabled', $this->daily->state($id)['reason']);
        $this->assertNull($this->daily->begin($id));
    }

    public function test_leaving_mid_question_registers_it_as_unanswered_when_coming_back() : void
    {
        $id = (string) User::factory()->create()->id;
        $q = $this->daily->begin($id);
        $this->assertSame('playing', $this->daily->state($id)['status']);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(10));
        $state = $this->daily->state($id);

        $this->assertSame('between', $state['status']);
        $this->assertSame(1, $state['answered']);
        $this->assertNotSame($q['id'], $this->daily->begin($id)['id'], 'sigue con la pregunta siguiente');
    }

    public function test_streak_counts_consecutive_days_and_survives_until_the_day_ends() : void
    {
        $id = (string) User::factory()->create()->id;
        $db = DB::connection('pgsql_trivia');
        foreach (['2027-02-07', '2027-02-08', '2027-02-09'] as $date) {
            $challenge = BaseModel::generateSnowflakeId();
            $db->table('trivia_daily_challenges')->insert(['id' => $challenge, 'challenge_date' => $date, 'question_ids' => '[]']);
            $db->table('trivia_daily_attempts')->insert(['id' => BaseModel::generateSnowflakeId(), 'challenge_id' => $challenge, 'user_id' => $id, 'finished_at' => now()]);
        }

        $this->assertSame(3, $this->daily->streak($id), 'hoy aún no se juega: la racha sigue viva');

        // Jugar hoy suma uno más.
        for ($i = 0; $i < 3; $i++) {
            $q = $this->daily->begin($id);
            $this->daily->answer($id, $q['id'], 1);
        }
        $this->assertSame(4, $this->daily->streak($id));

        // Saltarse un día la rompe.
        CarbonImmutable::setTestNow('2027-02-12 12:00:00');
        $this->assertSame(0, $this->daily->streak($id));
    }

    public function test_the_http_flow_works_for_a_player_and_rejects_bad_input() : void
    {
        $role = Role::where('name', 'player')->where('guard_name', 'web')->first();
        if (! $role) {
            $role = new Role(['name' => 'player', 'guard_name' => 'web', 'prefix' => 'PLAYER', 'type' => 'web', 'status' => true]);
            $role->id = (string) BaseModel::generateSnowflakeId();
            $role->save();
        }
        $user = User::factory()->create();
        $user->assignRole('player');

        $this->actingAs($user)->get('/trivia-game/daily')->assertOk();
        $q = $this->actingAs($user)->postJson('/trivia-game/daily/begin')->assertOk()->json('question');
        $this->actingAs($user)->postJson('/trivia-game/daily/answer', ['question_id' => $q['id'], 'selected_option_index' => 9])->assertStatus(422);
        $this->actingAs($user)->postJson('/trivia-game/daily/answer', ['question_id' => $q['id'], 'selected_option_index' => 1])->assertOk()->assertJson(['is_correct' => true]);
        $this->actingAs($user)->postJson('/trivia-game/daily/answer', ['question_id' => $q['id'], 'selected_option_index' => 1])->assertStatus(409);
    }

    public function test_the_ranking_orders_by_score_then_correct_answers_then_time() : void
    {
        $fast = (string) User::factory()->create(['username' => 'rapido'])->id;
        $slow = (string) User::factory()->create(['username' => 'lento'])->id;

        foreach ([[$slow, 9], [$fast, 1]] as [$id, $seconds]) {
            for ($i = 0; $i < 3; $i++) {
                $q = $this->daily->begin($id);
                CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds($seconds));
                $this->daily->answer($id, $q['id'], 1);
            }
        }

        $ranking = $this->daily->state($fast)['ranking'];
        $this->assertSame(['rapido', 'lento'], array_column($ranking, 'name'));
        $this->assertSame(2, $this->daily->state($slow)['my_rank']);
    }
}
