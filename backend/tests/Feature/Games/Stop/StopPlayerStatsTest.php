<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopPlayerStat;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopWord;
use App\Domains\Games\Stop\Services\StopGameService;
use App\Domains\Games\Stop\Services\StopPlayerStatsService;
use App\Domains\Games\Stop\Services\StopRoundService;
use App\Domains\Games\Stop\Services\StopWordNormalizer;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Estadísticas acumuladas y ranking: se guardan al terminar la partida y sobreviven a la retención. */
class StopPlayerStatsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp() : void
    {
        parent::setUp();
        Cache::flush();
        config(['stop.enabled' => true, 'stop.min_seconds_before_stop' => 0, 'stop.countdown_seconds' => 3, 'stop.stats.min_games_for_ranking' => 2]);
    }

    #[Test]
    public function a_failure_recording_stats_never_breaks_the_caller() : void
    {
        app(StopPlayerStatsService::class)->recordFinishedGame('no-existe');

        $this->assertSame(0, StopPlayerStat::query()->count());
    }

    #[Test]
    public function a_player_who_left_and_a_win_without_rivals_do_not_count() : void
    {
        [$stays, $left] = [User::factory()->create(), User::factory()->create()];
        $game = $this->finishedGame([[$stays, 100, 1], [$left, 50, 2]], leftUsers: [$left]);

        $this->assertNull(StopPlayerStat::find((string) $left->id), 'quien salió antes del final no suma partida');
        $solo = StopPlayerStat::find((string) $stays->id);
        $this->assertSame(1, $solo->games_played);
        $this->assertSame(0, $solo->games_won, 'ganar sin rivales no es una victoria');
        $this->assertNotNull($game);
    }

    #[Test]
    public function finishing_a_game_records_games_wins_points_answers_and_stops_for_the_players_who_stayed() : void
    {
        $t0 = CarbonImmutable::parse('2027-01-10 12:00:00');
        $host = User::factory()->create();
        $room = StopRoom::create(['code' => strtoupper(Str::random(8)), 'title' => 'S', 'host_id' => $host->id, 'max_players' => 10, 'rounds_count' => 1, 'categories_per_round' => 2, 'round_seconds' => 60, 'grace_seconds' => 5]);
        foreach (['Nombre', 'Animal', 'Ciudad'] as $n) {
            StopCategory::create(['name' => $n, 'slug' => Str::slug($n) . '-' . Str::random(4)]);
        }
        [$winner, $loser] = [User::factory()->create(), User::factory()->create()];
        $games = app(StopGameService::class);
        $game = $games->createGame($room);
        $games->join($game, (string) $winner->id);
        $games->join($game, (string) $loser->id);
        $round = $games->start($game, $t0);

        $letter = $round->letter;
        [$c1, $c2] = $round->category_ids;
        foreach ([$c1, $c2] as $c) {
            StopWord::firstOrCreate(['category_id' => $c, 'word' => StopWordNormalizer::normalize("{$letter}ala")], ['letter' => $letter, 'status' => 'approved']);
        }

        $rounds = app(StopRoundService::class);
        $open = $t0->addSeconds(3);
        $rounds->saveAnswer($round->id, (string) $winner->id, $c1, "{$letter}ala", $open->addSeconds(5));
        $rounds->saveAnswer($round->id, (string) $winner->id, $c2, "{$letter}ala", $open->addSeconds(6));
        $rounds->saveAnswer($round->id, (string) $loser->id, $c1, 'zzzz', $open->addSeconds(7));
        $rounds->pressStop($round->id, (string) $winner->id, $open->addSeconds(10));
        $rounds->closeRound($round->id, $open->addSeconds(20));
        $this->assertNull($games->advance($game->fresh(), $open->addSeconds(30)), 'la partida debe terminar');

        $w = StopPlayerStat::find((string) $winner->id);
        $l = StopPlayerStat::find((string) $loser->id);
        $this->assertSame(1, $w->games_played);
        $this->assertSame(1, $w->games_won);
        $this->assertSame(1, $w->stops_pressed);
        $this->assertSame(2, $w->answers_total);
        $this->assertSame(2, $w->answers_valid);
        $this->assertGreaterThan(0, $w->total_points);
        $this->assertSame($w->total_points, $w->best_game_score);
        $this->assertSame(1, $l->games_played);
        $this->assertSame(0, $l->games_won);
        $this->assertSame(1, $l->answers_total);
        $this->assertSame(0, $l->answers_valid);
        $this->assertNull(StopPlayerStat::find((string) $host->id), 'el anfitrión que no jugó no tiene estadísticas');
    }

    #[Test]
    public function stats_accumulate_across_games_and_best_score_keeps_the_maximum() : void
    {
        $user = User::factory()->create();
        $service = app(StopPlayerStatsService::class);

        $this->finishedGame([[$user, 300, 1], [User::factory()->create(), 100, 2]]);
        $this->finishedGame([[$user, 80, 2], [User::factory()->create(), 200, 1]]);

        $stat = StopPlayerStat::find((string) $user->id);
        $this->assertSame(2, $stat->games_played);
        $this->assertSame(1, $stat->games_won);
        $this->assertSame(380, $stat->total_points);
        $this->assertSame(300, $stat->best_game_score);
        $this->assertSame(0.5, $service->forUser((string) $user->id)['win_rate']);
    }

    #[Test]
    public function the_endpoint_returns_my_stats_and_the_board_without_real_names() : void
    {
        $user = User::factory()->create(['username' => 'jugador_uno', 'first_name' => 'NombreReal', 'last_name' => 'ApellidoReal']);
        StopPlayerStat::create(['user_id' => (string) $user->id, 'games_played' => 4, 'games_won' => 2, 'total_points' => 700]);

        $response = $this->actingAs($user)->getJson(route('stop.stats'));

        $response->assertOk()->assertJsonPath('me.games_played', 4)->assertJsonPath('me.rank', 1)->assertJsonPath('leaderboard.0.name', 'jugador_uno');
        $this->assertStringNotContainsString('NombreReal', $response->getContent());
        $this->assertStringNotContainsString('ApellidoReal', $response->getContent());
    }

    #[Test]
    public function the_leaderboard_orders_by_wins_then_points_and_hides_players_below_the_minimum() : void
    {
        $service = app(StopPlayerStatsService::class);
        $a = User::factory()->create(['username' => 'ana_stop']);
        $b = User::factory()->create(['username' => 'beto_stop']);
        $c = User::factory()->create(['username' => 'cris_stop']);
        $rows = [[$a, 5, 900], [$b, 5, 1200], [$c, 1, 5000]]; // [usuario, victorias, puntos]; c juega 1 sola vez
        foreach ($rows as [$u, $wins, $points]) {
            StopPlayerStat::create(['user_id' => (string) $u->id, 'games_played' => $u === $c ? 1 : 10, 'games_won' => $wins, 'total_points' => $points]);
        }

        $board = $service->leaderboard();

        $this->assertSame(['beto_stop', 'ana_stop'], array_column($board, 'name'), 'a igualdad de victorias gana quien tiene más puntos; c no llega al mínimo');
        $this->assertSame([1, 2], array_column($board, 'rank'));
        $this->assertSame(1, $service->forUser((string) $b->id)['rank']);
        $this->assertSame(2, $service->forUser((string) $a->id)['rank']);
        $this->assertNull($service->forUser((string) $c->id)['rank']);
    }

    /**
     * Crea una partida terminada y registra sus estadísticas.
     *
     * @param list<array{0: User, 1: int, 2: int}> $entries   [usuario, puntos, posición]
     * @param list<User>                           $leftUsers jugadores que salieron antes del final
     */
    private function finishedGame(array $entries, array $leftUsers = []) : StopGame
    {
        $room = StopRoom::create(['code' => strtoupper(Str::random(8)), 'title' => 'S', 'host_id' => $entries[0][0]->id, 'max_players' => 10, 'rounds_count' => 1, 'categories_per_round' => 2, 'round_seconds' => 60, 'grace_seconds' => 5, 'status' => 'finished']);
        $game = StopGame::create(['room_id' => $room->id, 'status' => 'finished', 'current_round' => 1, 'finished_at' => now()]);
        foreach ($entries as [$user, $score, $position]) {
            $left = collect($leftUsers)->contains(fn ($u) => $u->id === $user->id);
            StopPlayer::create(['game_id' => $game->id, 'user_id' => $user->id, 'total_score' => $score, 'position' => $position, 'left_at' => $left ? now() : null]);
        }
        app(StopPlayerStatsService::class)->recordFinishedGame((string) $game->id);

        return $game;
    }
}
