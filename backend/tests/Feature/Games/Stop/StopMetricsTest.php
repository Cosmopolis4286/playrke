<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Http\Controllers\Games\Stop\StopMetricsController;
use App\Http\Middleware\RoleMiddleware;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClassConstant;
use Tests\TestCase;

/** Vista web de métricas de Stop: mismas consultas que `stop:report` y `stop:health`, solo para administración y sin datos personales. */
class StopMetricsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp() : void
    {
        parent::setUp();
        config(['stop.enabled' => true, 'stop.locales' => ['en', 'es']]);
        Cache::flush();
    }

    #[Test]
    public function it_is_closed_to_regular_players() : void
    {
        $player = User::factory()->create();

        // El middleware de roles niega con redirección (web) o 403 (JSON): lo importante es que no devuelve datos.
        $page = $this->actingAs($player)->get(route('stop.admin.metrics'));
        $data = $this->actingAs($player)->getJson(route('stop.admin.metrics.data'));
        $this->assertContains($page->getStatusCode(), [302, 403]);
        $this->assertContains($data->getStatusCode(), [302, 401, 403]);
        $this->assertArrayNotHasKey('report', (array) $data->json());
    }

    #[Test]
    public function the_data_endpoint_returns_the_chosen_window_and_validates_it() : void
    {
        $this->withoutMiddleware(RoleMiddleware::class);
        $admin = User::factory()->create();

        $this->actingAs($admin)->getJson(route('stop.admin.metrics.data', ['days' => 7]))->assertOk()
            ->assertJsonPath('days', 7)->assertJsonStructure(['success', 'days', 'report' => ['games', 'cancelled_games', 'players_left', 'rounds', 'answers', 'letters', 'categories', 'invitations'], 'health' => ['live', 'alerts']]);
        $this->actingAs($admin)->getJson(route('stop.admin.metrics.data', ['days' => 0]))->assertOk()->assertJsonPath('days', 0);
        $this->actingAs($admin)->getJson(route('stop.admin.metrics.data'))->assertOk()->assertJsonPath('days', 30);
        $this->actingAs($admin)->getJson(route('stop.admin.metrics.data', ['days' => 15]))->assertStatus(422);
    }

    #[Test]
    public function the_page_carries_the_default_window_report_and_live_health() : void
    {
        $this->withoutMiddleware(RoleMiddleware::class);

        $this->actingAs(User::factory()->create())->get(route('stop.admin.metrics'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Games/Stop/Admin/Metrics')
                ->where('days', 30)->where('windows', [7, 30, 90, 0])
                ->has('metrics.report.games')->has('metrics.report.players_left')->has('metrics.report.invitations')->has('metrics.report.dictionary')
                ->has('metrics.health.live')->has('metrics.health.stuck')->has('metrics.health.queue')->has('metrics.generated_at'));
    }

    #[Test]
    public function the_payload_never_carries_player_identities() : void
    {
        $this->withoutMiddleware(RoleMiddleware::class);
        $this->finishedGame(now()->subDay(), left: 1);
        $json = json_encode($this->actingAs(User::factory()->create())->getJson(route('stop.admin.metrics.data', ['days' => 0]))->json());

        foreach (User::query()->pluck('username') as $username) {
            $this->assertStringNotContainsString((string) $username, (string) $json);
        }
        $this->assertStringNotContainsString('user_id', (string) $json);
    }

    #[Test]
    public function the_report_is_cached_for_a_minute_but_the_health_is_live() : void
    {
        $this->withoutMiddleware(RoleMiddleware::class);
        $admin = User::factory()->create();
        $first = $this->actingAs($admin)->getJson(route('stop.admin.metrics.data', ['days' => 0]))->json();

        $this->finishedGame(now()->subDay());
        StopGame::query()->where('status', 'finished')->latest('id')->first()?->update(['status' => 'playing']); // una partida en vivo
        $second = $this->actingAs($admin)->getJson(route('stop.admin.metrics.data', ['days' => 0]))->json();

        $this->assertSame($first['report']['games'], $second['report']['games'], 'el informe no cambia dentro del minuto');
        $this->assertSame(1, $second['health']['live']['playing_games'], 'la salud siempre es la actual');
        $this->assertSame(60, (new ReflectionClassConstant(StopMetricsController::class, 'CACHE_SECONDS'))->getValue());
    }

    #[Test]
    public function the_report_shows_real_numbers_and_the_window_filters_old_games() : void
    {
        $this->withoutMiddleware(RoleMiddleware::class);
        $this->finishedGame(now()->subDays(2), left: 1);
        $this->finishedGame(now()->subDays(60));
        $admin = User::factory()->create();

        $week = $this->actingAs($admin)->getJson(route('stop.admin.metrics.data', ['days' => 7]))->json('report');
        $all = $this->actingAs($admin)->getJson(route('stop.admin.metrics.data', ['days' => 0]))->json('report');

        $this->assertSame(1, $week['games']);
        $this->assertSame(1, $week['players_left']);
        $this->assertSame(2, $all['games']);
        $this->assertSame(1, $all['players_left']);
    }

    private function finishedGame(\Carbon\CarbonInterface $at, int $left = 0) : StopGame
    {
        $host = User::factory()->create();
        $room = StopRoom::create([
            'code' => strtoupper(Str::random(8)), 'title' => 'Sala', 'host_id' => $host->id, 'locale' => 'es', 'visibility' => 'public',
            'status' => 'finished', 'max_players' => 20, 'rounds_count' => 3, 'categories_per_round' => 3, 'round_seconds' => 60, 'grace_seconds' => 5,
        ]);
        $game = StopGame::create(['room_id' => $room->id, 'status' => 'finished', 'finished_at' => $at]);
        StopPlayer::create(['game_id' => $game->id, 'user_id' => $host->id]);
        $guest = User::factory()->create();
        StopPlayer::create(['game_id' => $game->id, 'user_id' => $guest->id, 'left_at' => $left ? now() : null]);

        return $game;
    }
}
