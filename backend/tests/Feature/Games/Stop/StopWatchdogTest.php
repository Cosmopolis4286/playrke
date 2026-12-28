<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Services\StopWatchdog;
use App\Events\Games\Stop\StopGameFinished;
use App\Events\Games\Stop\StopRoundClosed;
use App\Events\Games\Stop\StopRoundStarted;
use App\Events\Games\Stop\StopStopPressed;
use App\Http\Middleware\RoleMiddleware;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/** Barrido: retoma partidas cuando un job se perdió y cancela salas abandonadas. */
class StopWatchdogTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\MakesStopStaff;
    private string $gameId;

    private User $host;

    protected function setUp() : void
    {
        parent::setUp();
        config(['stop.enabled' => true, 'stop.waiting_ttl_minutes' => 60, 'stop.reveal_seconds' => 8, 'stop.reveal_seconds_max' => 8]);
        Queue::fake(); // los jobs "se pierden": solo el barrido puede retomar
        Event::fake([StopRoundStarted::class, StopStopPressed::class, StopRoundClosed::class, StopGameFinished::class]);
        $this->withoutMiddleware(RoleMiddleware::class);

        foreach (['Uno', 'Dos', 'Tres'] as $name) {
            StopCategory::create(['name' => $name, 'slug' => Str::slug($name) . '-' . Str::random(4)]);
        }
        $this->host = $this->stopStaff();
        $guest = User::factory()->create();

        $created = $this->actingAs($this->host)->postJson(route('stop.games.store'), ['title' => 'Barrido', 'rounds_count' => 2, 'categories_per_round' => 3, 'round_seconds' => 30])->assertCreated()->json();
        $this->gameId = $created['game_id'];
        $this->actingAs($guest)->postJson(route('stop.games.join'), ['code' => $created['code']])->assertOk();
    }

    #[Test]
    public function a_lost_close_job_is_recovered_and_then_the_lost_advance_job() : void
    {
        $this->actingAs($this->host)->postJson(route('stop.games.start', $this->gameId))->assertOk();
        $round = StopRound::firstOrFail();
        $watchdog = app(StopWatchdog::class);

        // Dentro del plazo (más cortesía): no toca nada.
        $this->travelTo($round->ends_at->addSeconds(5));
        $this->assertSame(0, $watchdog->sweep()['closed']);

        // Vencida: cierra la ronda.
        $this->travelTo($round->ends_at->addSeconds(20));
        $this->assertSame(1, $watchdog->sweep()['closed']);
        $this->assertSame('closed', $round->refresh()->status);
        $this->assertSame(0, $watchdog->sweep()['closed']); // idempotente

        // Revisión terminada y nadie avanzó: pasa a la ronda 2.
        $this->travelTo($round->closed_at->addSeconds(8 + 20));
        $this->assertSame(1, $watchdog->sweep()['advanced']);
        $this->assertSame(2, StopGame::findOrFail($this->gameId)->current_round);
    }

    #[Test]
    public function an_abandoned_waiting_room_is_cancelled_but_a_recent_one_is_not() : void
    {
        $watchdog = app(StopWatchdog::class);

        $this->travelTo(now()->addMinutes(30));
        $this->assertSame(0, $watchdog->sweep()['cancelled']);

        $this->travelTo(now()->addMinutes(40));
        $this->assertSame(1, $watchdog->sweep()['cancelled']);
        $this->assertSame('cancelled', StopGame::findOrFail($this->gameId)->status);
        $this->assertSame('cancelled', StopRoom::first()->status);
    }

    #[Test]
    public function joining_and_creating_rooms_are_rate_limited() : void
    {
        $user = User::factory()->create();
        $last = null;
        for ($i = 0; $i < 22; $i++) {
            $last = $this->actingAs($user)->postJson(route('stop.games.join'), ['code' => 'NOEXISTE'])->status();
        }

        $this->assertSame(429, $last);
    }

    #[Test]
    public function only_the_benign_rule_errors_are_silent_any_other_counts_and_is_logged() : void
    {
        \Illuminate\Support\Facades\Log::spy();
        $attempt = new ReflectionMethod(StopWatchdog::class, 'attempt');
        $watchdog = app(StopWatchdog::class);
        $result = ['closed' => 0, 'errors' => 0];

        foreach ([\App\Domains\Games\Stop\Exceptions\StopException::gameNotPlaying(), \App\Domains\Games\Stop\Exceptions\StopException::notYetClosable()] as $benign) {
            $args = [&$result, 'closed', fn () => throw $benign];
            $attempt->invokeArgs($watchdog, $args);
        }
        $this->assertSame(['closed' => 0, 'errors' => 0], $result, 'ya resuelto por otro camino: ni error ni cuenta');

        $args = [&$result, 'closed', fn () => throw \App\Domains\Games\Stop\Exceptions\StopException::notEnoughCategories()];
        $attempt->invokeArgs($watchdog, $args);

        $this->assertSame(1, $result['errors']);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->once();
    }

    #[Test]
    public function the_command_does_nothing_while_stop_is_disabled() : void
    {
        config(['stop.enabled' => false]);
        $this->travelTo(now()->addHours(3));

        $this->artisan('stop:sweep')->assertExitCode(0);
        $this->assertSame('waiting', StopGame::findOrFail($this->gameId)->status);

        config(['stop.enabled' => true]);
        $this->artisan('stop:sweep')->assertExitCode(0);
        $this->assertSame('cancelled', StopGame::findOrFail($this->gameId)->status);
    }

    #[Test]
    public function the_host_joins_the_game_when_the_room_is_created() : void
    {
        $this->assertTrue(StopPlayer::where(['game_id' => $this->gameId, 'user_id' => $this->host->id])->exists());
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{8}$/', StopRoom::first()->code);
    }
}
