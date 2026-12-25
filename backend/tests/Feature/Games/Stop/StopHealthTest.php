<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Models\StopWord;
use App\Domains\Games\Stop\Services\StopHealth;
use App\Http\Middleware\RoleMiddleware;
use App\Jobs\Games\Stop\CloseStopRound;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Métricas y alertas de salud de Stop. */
class StopHealthTest extends TestCase
{
    use RefreshDatabase;

    private StopCategory $category;

    private CarbonImmutable $now;

    protected function setUp() : void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2027-03-01 12:00:00');
        $this->travelTo($this->now); // created_at de lo que se crea coincide con el reloj de la prueba
        config([
            'stop.enabled' => true, 'stop.locales' => ['en', 'es'], 'stop.reveal_seconds' => 8, 'stop.reveal_seconds_max' => 8, 'stop.waiting_ttl_minutes' => 60,
            'stop.health.stuck_seconds' => 45, 'stop.health.close_latency_p95_seconds' => 10, 'stop.health.queue_backlog' => 2,
            'stop.moderation.max_pending_words' => 10, 'stop.queue' => null,
        ]);
        $this->category = StopCategory::create(['name' => 'Animal', 'slug' => 'animal-' . Str::random(4)]);
    }

    #[Test]
    public function a_backlog_in_the_stop_queue_raises_an_alert() : void
    {
        Queue::fake();
        config(['stop.queue' => 'stop']);
        foreach ([1, 2, 3] as $i) {
            CloseStopRound::dispatch((string) $i);
        }

        $snapshot = app(StopHealth::class)->snapshot($this->now);

        $this->assertSame(['name' => 'stop', 'size' => 3], $snapshot['queue']);
        $this->assertStringContainsString('3 jobs pendientes', implode(' ', $snapshot['alerts']));
    }

    #[Test]
    public function a_game_that_does_not_advance_after_the_review_is_reported() : void
    {
        $stalled = $this->game('playing');
        $this->round($stalled, 'closed', endsAt: $this->now->subMinutes(5), closedAt: $this->now->subMinutes(2));
        $fine = $this->game('playing');
        $this->round($fine, 'closed', endsAt: $this->now->subMinute(), closedAt: $this->now->subSeconds(10));

        $this->assertSame(1, app(StopHealth::class)->snapshot($this->now)['stuck']['games_not_advancing']);
    }

    #[Test]
    public function a_moderation_queue_close_to_its_cap_raises_an_alert_per_language() : void
    {
        foreach (range(1, 9) as $i) {
            StopWord::create(['category_id' => $this->category->id, 'locale' => 'es', 'word' => 'palabra' . chr(96 + $i), 'letter' => 'P', 'status' => 'pending']);
        }

        $snapshot = app(StopHealth::class)->snapshot($this->now);

        $this->assertSame(['pending' => 9, 'cap' => 10], $snapshot['pending_words']['es']);
        $this->assertSame(0, $snapshot['pending_words']['en']['pending']);
        $this->assertCount(1, $snapshot['alerts']);
        $this->assertStringContainsString('«es»', $snapshot['alerts'][0]);
    }

    #[Test]
    public function a_quiet_system_has_no_alerts_and_the_command_succeeds() : void
    {
        $snapshot = app(StopHealth::class)->snapshot($this->now);

        $this->assertSame([], $snapshot['alerts']);
        $this->assertSame(0, $snapshot['live']['playing_games']);
        $this->assertNull($snapshot['close_latency']['p95_seconds']);

        $this->artisan('stop:health')->expectsOutputToContain('sin alertas')->assertExitCode(0);
    }

    #[Test]
    public function a_round_that_is_overdue_beyond_the_grace_is_reported_as_stuck_but_not_before() : void
    {
        $game = $this->game('playing');
        $this->round($game, 'open', endsAt: $this->now->subSeconds(30)); // vencida hace 30 s: aún dentro de la holgura
        $this->assertSame(0, app(StopHealth::class)->snapshot($this->now)['stuck']['rounds_not_closed']);

        $this->round($this->game('playing'), 'open', endsAt: $this->now->subSeconds(60));
        $this->round($this->game('playing'), 'stopped', endsAt: $this->now->addMinute(), graceEndsAt: $this->now->subSeconds(90));

        $snapshot = app(StopHealth::class)->snapshot($this->now);
        $this->assertSame(2, $snapshot['stuck']['rounds_not_closed']);
        $this->assertStringContainsString('2 ronda(s) sin cerrar', $snapshot['alerts'][0]);
    }

    #[Test]
    public function a_waiting_room_past_its_time_that_the_sweep_did_not_cancel_is_reported() : void
    {
        $old = $this->game('waiting');
        StopGame::query()->whereKey($old->id)->update(['created_at' => $this->now->subMinutes(70)]);
        $this->game('waiting');

        $snapshot = app(StopHealth::class)->snapshot($this->now);

        $this->assertSame(1, $snapshot['stuck']['waiting_rooms_not_cancelled']);
        $this->assertSame(2, $snapshot['live']['waiting_rooms']);
    }

    #[Test]
    public function rounds_closed_more_than_an_hour_ago_do_not_count_for_latency() : void
    {
        $this->round($this->game('finished'), 'closed', endsAt: $this->now->subHours(3), closedAt: $this->now->subHours(3)->addSeconds(90));

        $this->assertSame(0, app(StopHealth::class)->snapshot($this->now)['close_latency']['samples']);
    }

    #[Test]
    public function the_admin_endpoint_returns_the_snapshot_and_is_closed_to_players() : void
    {
        $this->withoutMiddleware(RoleMiddleware::class);
        $this->actingAs(User::factory()->create())->getJson(route('stop.admin.health'))
            ->assertOk()->assertJsonStructure(['success', 'live', 'stuck', 'close_latency', 'queue', 'pending_words', 'alerts']);
    }

    #[Test]
    public function the_close_latency_is_measured_from_the_deadline_and_alerts_when_the_p95_is_high() : void
    {
        $game = $this->game('finished'); // terminada: así no cuenta como partida sin avanzar
        foreach ([1, 2, 3] as $late) {
            $this->round($game, 'closed', endsAt: $this->now->subMinutes(10), closedAt: $this->now->subMinutes(10)->addSeconds($late));
        }
        // Ronda con ¡STOP!: el plazo es el margen de gracia, no el reloj.
        $this->round($game, 'closed', endsAt: $this->now->subMinutes(5), stoppedAt: $this->now->subMinutes(6), graceEndsAt: $this->now->subMinutes(6)->addSeconds(5), closedAt: $this->now->subMinutes(6)->addSeconds(5 + 4));

        $latency = app(StopHealth::class)->snapshot($this->now)['close_latency'];
        $this->assertSame(4, $latency['samples']);
        $this->assertSame(4.0, $latency['max_seconds']);
        $this->assertSame(2.5, $latency['avg_seconds']);
        $this->assertSame([], app(StopHealth::class)->snapshot($this->now)['alerts']);

        $this->round($game, 'closed', endsAt: $this->now->subMinutes(2), closedAt: $this->now->subMinutes(2)->addSeconds(40));
        $this->assertStringContainsString('p95', implode(' ', app(StopHealth::class)->snapshot($this->now)['alerts']));
    }

    #[Test]
    public function with_alerts_the_command_fails_and_logs_a_critical_entry() : void
    {
        $this->round($this->game('playing'), 'open', endsAt: $this->now->subMinutes(5));
        \Illuminate\Support\Facades\Log::spy();

        $this->artisan('stop:health')->assertExitCode(1);

        \Illuminate\Support\Facades\Log::shouldHaveReceived('critical')->once();
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function game(string $status) : StopGame
    {
        $host = User::factory()->create();
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => 'Sala', 'host_id' => $host->id, 'locale' => 'en', 'visibility' => 'public',
            'status' => $status, 'max_players' => 20, 'rounds_count' => 3, 'categories_per_round' => 3, 'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
        $game = StopGame::create(['room_id' => $room->id, 'status' => $status, 'current_round' => 1]);
        StopPlayer::create(['game_id' => $game->id, 'user_id' => $host->id]);

        return $game;
    }

    private function round(StopGame $game, string $status, CarbonImmutable $endsAt, ?CarbonImmutable $stoppedAt = null, ?CarbonImmutable $graceEndsAt = null, ?CarbonImmutable $closedAt = null) : StopRound
    {
        return StopRound::create([
            'game_id' => $game->id, 'number' => ((int) StopRound::where('game_id', $game->id)->max('number')) + 1, 'letter' => 'A',
            'category_ids' => [(string) $this->category->id], 'status' => $status, 'started_at' => $endsAt->subMinute(), 'ends_at' => $endsAt,
            'stopped_at' => $stoppedAt, 'grace_ends_at' => $graceEndsAt, 'closed_at' => $closedAt,
        ]);
    }
}
