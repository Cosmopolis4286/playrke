<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Models\StopWord;
use App\Domains\Games\Stop\Services\StopBalanceReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StopBalanceReportTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $categories = [];

    protected function setUp() : void
    {
        parent::setUp();
        foreach (['Animal', 'Color'] as $name) {
            $this->categories[] = (string) StopCategory::create(['name' => $name, 'slug' => Str::slug($name)])->id;
        }
    }

    #[Test]
    public function an_empty_history_reports_zero_games_without_failing() : void
    {
        $report = app(StopBalanceReport::class)->generate();

        $this->assertSame(0, $report['games']);
        $this->assertSame([], $report['alerts']);
    }

    #[Test]
    public function it_summarizes_rounds_answers_letters_categories_and_the_dictionary() : void
    {
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $game = $this->finishedGame([$a, $b]);

        // Ronda 1: la cierra A con ¡STOP! a los 12 s (+25). Ronda 2: se acaba el tiempo.
        $r1 = $this->round($game, 1, 'A', stopper: $a, stopAfter: 12, adjustment: 25);
        $this->answer($r1, $a, 0, 'ant', 'valid', null, 150);
        $this->answer($r1, $a, 1, 'amber', 'valid', null, 100);
        $this->answer($r1, $b, 0, 'ant', 'valid', null, 50);
        $this->answer($r1, $b, 1, 'axxx', 'pending_review', 'unknown_word', 0);

        $r2 = $this->round($game, 2, 'B', stopper: null, stopAfter: null, adjustment: 0);
        $this->answer($r2, $a, 0, 'bee', 'valid', null, 100);
        $this->answer($r2, $b, 0, 'cat', 'invalid', 'wrong_letter', 0);

        StopWord::create(['category_id' => $this->categories[0], 'locale' => 'en', 'letter' => 'A', 'word' => 'ant', 'status' => 'approved']);
        StopWord::create(['category_id' => $this->categories[0], 'locale' => 'es', 'letter' => 'H', 'word' => 'hormiga', 'status' => 'pending']);

        $report = app(StopBalanceReport::class)->generate();

        $this->assertSame(1, $report['games']);
        $this->assertSame(2, $report['players']);
        $this->assertSame(2, $report['rounds']['closed']);
        $this->assertSame(1, $report['rounds']['stopped_by_player']);
        $this->assertSame(0.5, $report['rounds']['stop_rate']);
        $this->assertEquals(12.0, $report['rounds']['avg_stop_after_seconds']);
        $this->assertSame(1, $report['rounds']['stop_bonus']);
        $this->assertSame(0.0, $report['rounds']['penalty_rate']);

        $this->assertSame(6, $report['answers']['total']);
        $this->assertSame(['valid' => 4, 'pending_review' => 1, 'invalid' => 1], $report['answers']['by_status']);
        $this->assertSame(['unknown_word' => 1, 'wrong_letter' => 1], $report['answers']['by_reason']);
        $this->assertEquals(0.167, $report['answers']['unknown_rate']);
        $this->assertEquals(0.75, $report['answers']['fill_rate']); // 6 respuestas de 8 casillas (2 jugadores × 2 categorías × 2 rondas)
        $this->assertSame([150 => 1, 100 => 2, 50 => 1], $report['answers']['points_distribution']);

        $this->assertSame(['A', 'B'], array_keys($report['letters']));
        $this->assertEquals(0.25, $report['letters']['A']['unknown_rate']);
        $this->assertSame(['Animal', 'Color'], array_keys($report['categories']));
        $this->assertSame([['word' => 'axxx', 'category' => 'Color', 'times' => 1]], $report['top_unknown_words']);
        $this->assertSame(['en:approved' => 1, 'es:pending' => 1], $report['dictionary']);
        $this->assertSame([], $report['alerts']); // pocas partidas: sin alertas
    }

    #[Test]
    public function only_the_requested_window_is_counted() : void
    {
        $users = [User::factory()->create(), User::factory()->create()];
        $this->finishedGame($users, finishedAt: now()->subDays(60));
        $this->finishedGame($users, finishedAt: now()->subDay());

        $this->assertSame(1, app(StopBalanceReport::class)->generate(now()->subDays(30))['games']);
        $this->assertSame(2, app(StopBalanceReport::class)->generate()['games']);
    }

    #[Test]
    public function the_command_prints_a_summary_and_valid_json() : void
    {
        $users = [User::factory()->create(), User::factory()->create()];
        $game = $this->finishedGame($users);
        $round = $this->round($game, 1, 'A', stopper: $users[0], stopAfter: 20, adjustment: -25);
        $this->answer($round, $users[0], 0, 'ant', 'valid', null, 150);

        $this->artisan('stop:report')->assertExitCode(0)->expectsOutputToContain('Partidas terminadas: 1');

        $this->artisan('stop:report', ['--json' => true])->assertExitCode(0);
        $this->artisan('stop:report', ['--days' => 0])->assertExitCode(0);
    }

    #[Test]
    public function with_enough_games_it_raises_alerts_for_unknown_words_and_ignored_stop() : void
    {
        $users = [User::factory()->create(), User::factory()->create()];
        for ($i = 0; $i < StopBalanceReport::MIN_GAMES_FOR_ALERTS; $i++) {
            $game = $this->finishedGame($users);
            $round = $this->round($game, 1, 'Q', stopper: null, stopAfter: null, adjustment: 0);
            $this->answer($round, $users[0], 0, 'qzx' . $i, 'pending_review', 'unknown_word', 0);
        }

        $alerts = implode(' | ', app(StopBalanceReport::class)->generate()['alerts']);

        $this->assertStringContainsString('no está en el diccionario', $alerts);
        $this->assertStringContainsString('Casi nadie pulsa', $alerts);
    }

    private function answer(StopRound $round, User $user, int $categoryIndex, string $word, string $status, ?string $reason, int $points) : void
    {
        StopAnswer::create([
            'round_id' => $round->id, 'user_id' => $user->id, 'category_id' => $this->categories[$categoryIndex],
            'raw' => $word, 'normalized' => $word, 'status' => $status, 'reason' => $reason, 'points' => $points,
        ]);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** @param list<User> $users */
    private function finishedGame(array $users, $finishedAt = null) : StopGame
    {
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => 'Informe', 'host_id' => $users[0]->id, 'locale' => 'en',
            'max_players' => 10, 'rounds_count' => 2, 'categories_per_round' => 2, 'round_seconds' => 60, 'grace_seconds' => 5, 'status' => 'finished',
        ]);
        $game = StopGame::create(['room_id' => $room->id, 'status' => 'finished', 'finished_at' => $finishedAt ?? now(), 'current_round' => 2]);
        foreach ($users as $user) {
            StopPlayer::create(['game_id' => $game->id, 'user_id' => $user->id]);
        }

        return $game;
    }

    private function round(StopGame $game, int $number, string $letter, ?User $stopper, ?int $stopAfter, int $adjustment) : StopRound
    {
        $started = now()->subMinutes(10)->addMinutes($number);

        return StopRound::create([
            'game_id' => $game->id, 'number' => $number, 'letter' => $letter, 'category_ids' => $this->categories, 'status' => 'closed',
            'started_at' => $started, 'ends_at' => $started->copy()->addSeconds(60), 'closed_at' => $started->copy()->addSeconds(70),
            'stopped_by_user_id' => $stopper?->id, 'stopped_at' => $stopAfter !== null ? $started->copy()->addSeconds($stopAfter) : null,
            'stop_adjustment' => $adjustment,
        ]);
    }
}
