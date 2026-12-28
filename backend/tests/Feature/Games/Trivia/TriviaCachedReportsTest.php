<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Models\TriviaGame;
use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Models\TriviaScore;
use App\Http\Middleware\MultiPermissionMiddleware;
use App\Http\Middleware\RoleMiddleware;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Ranking y estadísticas globales se comparten un minuto; el lobby y la gestión de preguntas cuentan en un solo recorrido. */
class TriviaCachedReportsTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
        Cache::flush();
        $this->withoutMiddleware([MultiPermissionMiddleware::class, RoleMiddleware::class]);
        config(['rankings.trivia_min_games' => 1]); // estos tests usan una partida por jugador
    }

    #[Test]
    public function each_period_has_its_own_cached_ranking_and_unknown_periods_fall_back_to_all() : void
    {
        config(['trivia.reports.cache_seconds' => 60]);
        $viewer = User::factory()->create();
        $this->score(User::factory()->create(), 500);

        $this->actingAs($viewer)->get('/trivia/leaderboard?period=week')->assertOk()->assertInertia(fn ($p) => $p->where('period', 'week'));
        $this->actingAs($viewer)->get('/trivia/leaderboard?period=cualquier-cosa')->assertOk()->assertInertia(fn ($p) => $p->where('period', 'all')->has('players', 1));
    }

    #[Test]
    public function the_global_stats_add_up_the_same_in_one_pass_per_table() : void
    {
        config(['trivia.reports.cache_seconds' => 0]);
        $viewer = User::factory()->create();
        $rooms = [];
        foreach (['waiting', 'waiting', 'playing', 'closed', 'cancelled'] as $status) {
            $rooms[] = TriviaRoom::create(['code' => strtoupper(Str::random(8)), 'title' => 'S', 'host_id' => '1', 'status' => $status, 'max_players' => 10, 'question_count' => 2, 'time_per_question' => 30]);
        }
        TriviaQuestion::create(['question_text' => 'A', 'options' => ['A', 'B'], 'correct_option_index' => 0, 'time_limit_seconds' => 15, 'is_active' => true, 'difficulty' => 'easy']);
        TriviaQuestion::create(['question_text' => 'B', 'options' => ['A', 'B'], 'correct_option_index' => 0, 'time_limit_seconds' => 15, 'is_active' => false, 'difficulty' => 'hard']);
        $this->score(User::factory()->create(), 300);
        $pg = \Illuminate\Support\Facades\DB::connection('pgsql_trivia');
        $u1 = (string) User::factory()->create()->id;
        $u2 = (string) User::factory()->create()->id;
        foreach ([[$u1, 'winner', 50], [$u1, 'abandoned', 0], [$u2, 'registered', 0]] as $i => [$user, $status, $prize]) {
            $pg->table('trivia_participants')->insert([
                'id' => (string) (910000000000000000 + $i), 'room_id' => (string) $rooms[$i]->id, 'user_id' => $user, 'status' => $status,
                'prize_won' => $prize, 'registered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->actingAs($viewer)->get('/trivia/stats')->assertOk()->assertInertia(fn ($p) => $p
            ->where('roomStats.total', 6)->where('roomStats.waiting', 2)->where('roomStats.playing', 1)->where('roomStats.finished', 2)->where('roomStats.cancelled', 1)
            ->where('gameStats.total', 1)->where('gameStats.finished', 1)->where('gameStats.playing', 0)
            ->where('questionStats.total', 2)->where('questionStats.active', 1)
            ->where('participantStats.total', 3)->where('participantStats.unique_users', 2)->where('participantStats.winners', 1)->where('participantStats.abandoned', 1)->where('participantStats.total_prizes', 50)
            ->where('accuracyRate', 100));
    }

    #[Test]
    public function the_global_stats_are_cached_too() : void
    {
        config(['trivia.reports.cache_seconds' => 60]);
        $viewer = User::factory()->create();

        $this->actingAs($viewer)->get('/trivia/stats')->assertOk()->assertInertia(fn ($p) => $p->where('questionStats.total', 0)->has('generatedAt'));
        TriviaQuestion::create(['question_text' => 'Q', 'options' => ['A', 'B'], 'correct_option_index' => 0, 'time_limit_seconds' => 15, 'is_active' => true]);

        $this->actingAs($viewer)->get('/trivia/stats')->assertOk()->assertInertia(fn ($p) => $p->where('questionStats.total', 0));
        config(['trivia.reports.cache_seconds' => 0]);
        $this->actingAs($viewer)->get('/trivia/stats')->assertOk()->assertInertia(fn ($p) => $p->where('questionStats.total', 1));
    }

    #[Test]
    public function the_leaderboard_is_shared_for_a_while_and_recomputed_when_the_cache_is_off() : void
    {
        config(['trivia.reports.cache_seconds' => 60, 'rankings.trivia_all_cache_seconds' => 60]);
        $viewer = User::factory()->create();
        $this->score(User::factory()->create(['username' => 'primero']), 500);

        $first = $this->actingAs($viewer)->get('/trivia/leaderboard')->assertOk()->assertInertia(fn ($p) => $p->has('players', 1)->has('generatedAt'));
        $generatedAt = $first->viewData('page')['props']['generatedAt'];

        $this->score(User::factory()->create(['username' => 'segundo']), 400);
        // Dentro de la vigencia sigue el mismo ranking (y la misma hora de cálculo, que la pantalla muestra)…
        $this->actingAs($viewer)->get('/trivia/leaderboard')->assertOk()->assertInertia(fn ($p) => $p->has('players', 1)->where('generatedAt', $generatedAt));

        // …y sin caché se recalcula.
        config(['trivia.reports.cache_seconds' => 0, 'rankings.trivia_all_cache_seconds' => 0]);
        $this->actingAs($viewer)->get('/trivia/leaderboard')->assertOk()->assertInertia(fn ($p) => $p->has('players', 2));
    }

    #[Test]
    public function the_lobby_counts_waiting_and_playing_rooms_in_one_query() : void
    {
        $viewer = User::factory()->create();
        foreach (['waiting', 'waiting', 'playing', 'closed'] as $status) {
            TriviaRoom::create(['code' => strtoupper(Str::random(8)), 'title' => 'S', 'host_id' => '1', 'status' => $status, 'max_players' => 10, 'question_count' => 2, 'time_per_question' => 30]);
        }

        $this->actingAs($viewer)->get('/trivia/lobby')->assertOk()
            ->assertInertia(fn ($p) => $p->where('stats.waiting', 2)->where('stats.playing', 1)->where('stats.total', 3)->has('rooms', 3));
    }

    #[Test]
    public function the_question_bank_counts_in_one_pass_and_the_search_escapes_wildcards() : void
    {
        $admin = $this->admin();
        foreach ([['Dificultad 100% real', 'easy', true], ['Otra cosa', 'hard', false], ['Algo_mas', 'medium', true]] as [$text, $difficulty, $active]) {
            TriviaQuestion::create(['question_text' => $text, 'options' => ['A', 'B'], 'correct_option_index' => 0, 'time_limit_seconds' => 15, 'is_active' => $active, 'difficulty' => $difficulty]);
        }

        $this->actingAs($admin)->get('/trivia-questions/room/all')->assertOk()->assertInertia(fn ($p) => $p
            ->where('stats.total', 3)->where('stats.active', 2)->where('stats.easy', 1)->where('stats.medium', 1)->where('stats.hard', 1));

        // "%" y "_" se buscan tal cual: antes "%" coincidía con todo.
        $this->actingAs($admin)->get('/trivia-questions/room/all?search=' . urlencode('%'))->assertOk()
            ->assertInertia(fn ($p) => $p->has('questions.data', 1)->where('questions.data.0.question_text', 'Dificultad 100% real'));
        $this->actingAs($admin)->get('/trivia-questions/room/all?search=' . urlencode('o_m'))->assertOk()
            ->assertInertia(fn ($p) => $p->has('questions.data', 1)->where('questions.data.0.question_text', 'Algo_mas'));
    }

    private function admin() : User
    {
        $role = Role::where('name', 'admin')->where('guard_name', 'web')->first();
        if (! $role) {
            $role = new Role(['name' => 'admin', 'guard_name' => 'web', 'prefix' => 'ADMIN', 'type' => 'web', 'status' => true]);
            $role->id = (string) (700000000000000000 + random_int(1, 99999));
            $role->save();
        }
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    private function score(User $user, int $points) : void
    {
        $room = TriviaRoom::create(['code' => strtoupper(Str::random(8)), 'title' => 'R', 'host_id' => '1', 'status' => 'closed', 'max_players' => 10, 'question_count' => 2, 'time_per_question' => 30]);
        $game = TriviaGame::create(['room_id' => (string) $room->id, 'game_code' => strtoupper(Str::random(6)), 'status' => 'finished', 'total_questions' => 5, 'time_per_question' => 15, 'player_count' => 1, 'started_at' => now()]);
        TriviaScore::create(['game_id' => (string) $game->id, 'player_id' => (string) $user->id, 'final_score' => $points, 'correct_answers' => 5, 'position' => 1]);
    }
}
