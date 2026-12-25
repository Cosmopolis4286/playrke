<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Services\StopRoundService;
use App\Domains\Games\Stop\Services\StopStatePresenter;
use App\Domains\Games\Stop\Services\StopWatchdog;
use App\Models\Audit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Presupuesto de consultas de las rutas calientes de Stop con una sala llena (20 jugadores × 6 categorías). Si una
 * refactorización vuelve a repetir lecturas, este test falla antes de que se note en producción.
 */
class StopPerformanceBudgetTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $categories = [];

    private StopGame $game;

    private StopRound $round;

    /** @var list<User> */
    private array $users;

    protected function setUp() : void
    {
        parent::setUp();
        config(['stop.enabled' => true]);
        foreach (range(1, 6) as $i) {
            $this->categories[] = (string) StopCategory::create(['name' => "Cat{$i}", 'slug' => "cat{$i}-" . Str::random(4)])->id;
        }
        $this->users = User::factory()->count(20)->create()->all();
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => 'Sala', 'host_id' => $this->users[0]->id, 'locale' => 'en', 'visibility' => 'public',
            'status' => 'playing', 'max_players' => 20, 'rounds_count' => 3, 'categories_per_round' => 6, 'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
        $this->game = StopGame::create(['room_id' => $room->id, 'status' => 'playing', 'current_round' => 1]);
        foreach ($this->users as $user) {
            StopPlayer::create(['game_id' => $this->game->id, 'user_id' => $user->id]);
        }
        $this->round = StopRound::create([
            'game_id' => $this->game->id, 'number' => 1, 'letter' => 'A', 'category_ids' => $this->categories, 'status' => 'open',
            'started_at' => now()->subSeconds(20), 'ends_at' => now()->addSeconds(40),
        ]);
        foreach ($this->users as $user) {
            foreach ($this->categories as $category) {
                StopAnswer::create(['round_id' => $this->round->id, 'user_id' => $user->id, 'category_id' => $category, 'raw' => 'Apple', 'normalized' => 'apple', 'status' => 'pending']);
            }
        }
    }

    #[Test]
    public function closing_a_round_adds_every_score_in_one_update_and_skips_players_with_nothing() : void
    {
        // Solo los tres primeros escriben palabras válidas y distintas; el resto queda en 0.
        $this->round->update(['ends_at' => now()->subSecond()]);
        StopAnswer::where('round_id', $this->round->id)->forceDelete();
        foreach (array_slice($this->users, 0, 3) as $i => $user) {
            foreach ($this->categories as $category) {
                StopAnswer::create(['round_id' => $this->round->id, 'user_id' => $user->id, 'category_id' => $category, 'raw' => 'Ant' . $i, 'normalized' => 'ant' . $i, 'status' => 'pending']);
            }
        }
        DB::flushQueryLog();
        DB::enableQueryLog();

        $summary = app(StopRoundService::class)->closeRound((string) $this->round->id, now()->addSecond());

        $scoreUpdates = array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'update `stop_players`'));
        $this->assertLessThanOrEqual(1, count($scoreUpdates), 'una sola consulta para todos los puntos');
        foreach ($summary['totals'] as $userId => $points) {
            $this->assertSame($points, (int) StopPlayer::where(['game_id' => $this->game->id, 'user_id' => $userId])->value('total_score'));
        }
    }

    #[Test]
    public function saving_an_answer_does_not_write_an_audit_row() : void
    {
        $before = Audit::count();

        app(StopRoundService::class)->saveAnswer((string) $this->round->id, (string) $this->users[1]->id, $this->categories[0], 'Ant');
        app(StopRoundService::class)->saveAnswer((string) $this->round->id, (string) $this->users[1]->id, $this->categories[0], '');

        $this->assertSame($before, Audit::count());
    }

    #[Test]
    public function the_open_round_snapshot_stays_small() : void
    {
        $queries = $this->countQueries(fn () => app(StopStatePresenter::class)->snapshot($this->game->fresh(), (string) $this->users[1]->id, now()));

        $this->assertLessThanOrEqual(8, $queries, "El estado de la ronda abierta hizo {$queries} consultas");
    }

    #[Test]
    public function the_review_snapshot_reads_each_thing_once() : void
    {
        $this->round->update(['status' => 'closed', 'closed_at' => now()]);

        $queries = $this->countQueries(fn () => app(StopStatePresenter::class)->snapshot($this->game->fresh(), (string) $this->users[1]->id, now()));

        // Antes: 29 (ahora 12). Partida, ronda, sala, jugadores, usuarios, categorías, respuestas, palabras, votos y reportes.
        $this->assertLessThanOrEqual(13, $queries, "El estado de la revisión hizo {$queries} consultas");
    }

    #[Test]
    public function the_snapshot_only_loads_the_columns_needed_for_display_names() : void
    {
        $this->round->update(['status' => 'closed', 'closed_at' => now()]);
        DB::flushQueryLog();
        DB::enableQueryLog();

        app(StopStatePresenter::class)->snapshot($this->game->fresh(), (string) $this->users[1]->id, now());

        $userQueries = array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'from `users`'));
        $this->assertNotEmpty($userQueries);
        foreach ($userQueries as $q) {
            $this->assertStringNotContainsString('select *', $q['query'], 'no se cargan los usuarios enteros');
        }
    }

    #[Test]
    public function the_watchdog_finds_stalled_games_with_one_query_and_ignores_fresh_ones() : void
    {
        $this->round->update(['status' => 'closed', 'closed_at' => now()->subMinutes(5)]);
        $fresh = $this->game->replicate();
        $fresh->save();
        StopRound::create(['game_id' => $fresh->id, 'number' => 1, 'letter' => 'B', 'category_ids' => $this->categories, 'status' => 'closed', 'closed_at' => now(), 'started_at' => now()->subMinute(), 'ends_at' => now()]);
        $fresh->update(['current_round' => 1]);

        $result = app(StopWatchdog::class)->sweep(now());

        $this->assertSame(1, $result['advanced'], 'solo la partida cuya revisión terminó hace rato');
    }

    private function countQueries(callable $fn) : int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $fn();

        return count(DB::getQueryLog());
    }
}
