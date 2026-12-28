<?php

declare(strict_types=1);

namespace Tests\Feature\Rankings;

use App\Domains\Games\Stop\Models\StopPlayerStat;
use App\Domains\Games\Stop\Services\StopPlayerStatsService;
use App\Domains\Games\Trivia\Models\TriviaGame;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Models\TriviaScore;
use App\Domains\Games\Trivia\Models\TriviaSkillRating;
use App\Domains\Games\Trivia\Services\SkillRatingService;
use App\Domains\Platform\WinEvent\Models\WinEvent;
use App\Domains\Platform\WinEvent\Services\WinEventLeaderboardService;
use App\Http\Middleware\MultiPermissionMiddleware;
use App\Http\Middleware\RoleMiddleware;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Throwable;

class RankingHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
        Cache::flush();
        $this->withoutMiddleware([MultiPermissionMiddleware::class, RoleMiddleware::class]);
        config(['trivia.reports.cache_seconds' => 0, 'rankings.trivia_all_cache_seconds' => 0, 'rankings.cache_seconds' => 0]);
    }

    #[Test]
    public function a_failed_update_does_not_burn_the_game_marker() : void
    {
        [$a, $b] = [(string) Str::uuid(), (string) Str::uuid()];
        $svc = app(SkillRatingService::class);
        $bad = $this->ranks($a, $b);
        unset($bad[1]['playerId']); // fuerza un fallo dentro de la transacción

        try {
            $svc->updateAfterGame($bad, 'game-x');
        } catch (Throwable) {
        }

        $this->assertSame(0, DB::connection('pgsql_trivia')->table('trivia_rating_applications')->where('game_id', 'game-x')->count());
        $this->assertTrue($svc->updateAfterGame($this->ranks($a, $b), 'game-x'));
    }

    #[Test]
    public function a_game_is_applied_to_the_ratings_only_once() : void
    {
        [$a, $b] = [(string) Str::uuid(), (string) Str::uuid()];
        $svc = app(SkillRatingService::class);

        $this->assertTrue($svc->updateAfterGame($this->ranks($a, $b), 'game-1'));
        $this->assertFalse($svc->updateAfterGame($this->ranks($a, $b), 'game-1'));
        $this->assertTrue($svc->updateAfterGame($this->ranks($a, $b), 'game-2'));

        $this->assertSame(2, TriviaSkillRating::where('user_id', $a)->value('games_played'));
        $this->assertSame(2, DB::connection('pgsql_trivia')->table('trivia_rating_applications')->count());
    }

    #[Test]
    public function the_admin_overview_counts_rankings_without_personal_data() : void
    {
        config(['rankings.skill_min_games' => 1]);
        $admin = User::factory()->create();
        Permission::firstOrCreate(['name' => 'users.view', 'guard_name' => 'web']);
        $admin->givePermissionTo('users.view');
        $u = User::factory()->create();
        app(SkillRatingService::class)->updateAfterGame($this->ranks((string) $u->id, (string) User::factory()->create()->id), 'g-1');

        $res = $this->actingAs($admin)->getJson('/admin/rankings/overview')->assertOk();

        $res->assertJsonPath('skill.rated', 2)->assertJsonPath('skill.ranked', 2)->assertJsonPath('skill.applications_by_day.0.games', 1);
        $this->assertStringNotContainsString($u->email, $res->getContent());
    }

    #[Test]
    public function the_own_stop_rank_matches_the_table_position_with_exact_ties() : void
    {
        config(['stop.stats.min_games_for_ranking' => 1]);
        $users = User::factory()->count(3)->create();
        foreach ($users as $u) {
            StopPlayerStat::create(['user_id' => (string) $u->id, 'games_played' => 3, 'games_won' => 2, 'total_points' => 50]);
        }
        $svc = app(StopPlayerStatsService::class);

        $board = $svc->leaderboard();

        foreach ($board as $row) {
            $this->assertSame($row['rank'], $svc->forUser($row['user_id'])['rank']);
        }
    }

    #[Test]
    public function the_public_winners_ranking_shows_only_a_masked_username_and_uses_the_cache() : void
    {
        config(['rankings.cache_seconds' => 60]);
        $u = User::factory()->create(['username' => 'jugador99', 'first_name' => 'Marcelo', 'last_name' => 'Pereira']);
        $this->win($u, 50);

        $first = app(WinEventLeaderboardService::class)->weeklyTopWinners();
        $this->win($u, 50); // no cambia dentro de la caché
        $second = app(WinEventLeaderboardService::class)->weeklyTopWinners();

        $this->assertSame('jug****', $first->first()['winner_name']);
        $this->assertStringNotContainsString('Mar', json_encode($first->all()));
        $this->assertSame(1, $second->first()['wins_count']);
    }

    #[Test]
    public function the_skill_ranking_page_lists_ranked_players_without_ids() : void
    {
        config(['rankings.skill_min_games' => 2]);
        [$me, $top, $newbie] = [User::factory()->create(), User::factory()->create(), User::factory()->create()];
        foreach ([[$me, 1100, 3], [$top, 1600, 10], [$newbie, 2000, 1]] as [$u, $rating, $games]) {
            TriviaSkillRating::forUser((string) $u->id)->update(['rating' => $rating, 'games_played' => $games, 'tier' => TriviaSkillRating::tierForRating($rating)]);
        }

        $this->actingAs($me)->get('/trivia/skill-ranking')->assertOk()->assertInertia(fn ($p) => $p
            ->component('Games/Trivia/SkillRanking')
            ->has('players', 2)
            ->where('players.0.name', $top->username)
            ->where('players.1.is_me', true)
            ->where('me.rank', 2)
            ->missing('players.0._user_id')
            ->missing('players.0.user_id'));

        $this->actingAs($me)->get('/trivia/skill-ranking?tier=gold')->assertInertia(fn ($p) => $p->has('players', 1)->where('tier', 'gold'));
    }

    #[Test]
    public function the_stop_leaderboard_has_no_user_ids_and_marks_the_viewer() : void
    {
        config(['stop.enabled' => true, 'stop.stats.min_games_for_ranking' => 1]);
        [$me, $other] = [User::factory()->create(), User::factory()->create()];
        foreach ([[$me, 5], [$other, 5]] as [$u, $w]) {
            StopPlayerStat::create(['user_id' => (string) $u->id, 'games_played' => 5, 'games_won' => $w, 'total_points' => 100]);
        }

        $res = $this->actingAs($me)->getJson('/stop/stats')->assertOk();

        $rows = $res->json('leaderboard');
        $this->assertCount(2, $rows);
        $this->assertArrayNotHasKey('user_id', $rows[0]);
        $this->assertArrayNotHasKey('me_id', $res->json());
        $this->assertSame(1, collect($rows)->where('is_me', true)->count());
    }

    #[Test]
    public function the_trivia_leaderboard_hides_user_ids_requires_a_minimum_and_breaks_ties() : void
    {
        config(['rankings.trivia_min_games' => 2]);
        $viewer = User::factory()->create();
        [$x, $y, $lucky] = [User::factory()->create(), User::factory()->create(), User::factory()->create()];
        $this->score($x, 100);
        $this->score($x, 100);
        $this->score($y, 100);
        $this->score($y, 100, true); // mismo puntaje total, más victorias → primero
        $this->score($lucky, 5000); // una sola partida: no entra en «all»

        $res = $this->actingAs($viewer)->get('/trivia/leaderboard');

        $res->assertOk()->assertInertia(fn ($p) => $p->has('players', 2)->where('players.0.name', $y->username)->where('players.1.name', $x->username)->missing('players.0.player_id'));
        $this->actingAs($viewer)->get('/trivia/leaderboard?period=week')->assertInertia(fn ($p) => $p->has('players', 3));
    }

    #[Test]
    public function winners_ties_are_broken_deterministically() : void
    {
        [$a, $b] = [User::factory()->create(['username' => 'aaaaaaa']), User::factory()->create(['username' => 'bbbbbbb'])];
        $this->win($a, 10);
        $this->win($b, 10);

        $names = app(WinEventLeaderboardService::class)->weeklyTopWinners()->pluck('winner_name')->all();
        $again = app(WinEventLeaderboardService::class)->weeklyTopWinners()->pluck('winner_name')->all();

        $this->assertSame($names, $again);
        $this->assertCount(2, $names);
    }

    private function ranks(string $a, string $b) : array
    {
        return [
            ['playerId' => $a, 'position' => 1, 'correctAnswers' => 5, 'totalQuestions' => 10, 'avgTimeMs' => 1000],
            ['playerId' => $b, 'position' => 2, 'correctAnswers' => 3, 'totalQuestions' => 10, 'avgTimeMs' => 1000],
        ];
    }

    private function score(User $user, int $points, bool $winner = false) : void
    {
        $room = TriviaRoom::create(['code' => strtoupper(Str::random(8)), 'title' => 'R', 'host_id' => '1', 'status' => 'closed', 'max_players' => 10, 'question_count' => 2, 'time_per_question' => 30]);
        $game = TriviaGame::create(['room_id' => (string) $room->id, 'game_code' => strtoupper(Str::random(6)), 'status' => 'finished', 'total_questions' => 5, 'time_per_question' => 15, 'player_count' => 1, 'started_at' => now()]);
        TriviaScore::create(['game_id' => (string) $game->id, 'player_id' => (string) $user->id, 'final_score' => $points, 'correct_answers' => 5, 'position' => 1, 'is_winner' => $winner]);
    }

    private function win(User $user, float $usd) : void
    {
        WinEvent::create([
            'user_id' => $user->id, 'game_slug' => 'bingo', 'game_name' => 'Bingo', 'source_type' => WinEvent::SOURCE_ADMIN_MANUAL,
            'prize_kind' => WinEvent::PRIZE_MONEY, 'prize_label' => 'x', 'amount_usd' => $usd,
        ]);
    }
}
