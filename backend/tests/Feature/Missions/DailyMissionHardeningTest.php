<?php

namespace Tests\Feature\Missions;

use App\Models\DailyMission;
use App\Models\User;
use App\Models\UserDailyMissionProgress;
use App\Models\UserLevel;
use App\Services\Games\DailyMissionService;
use App\Services\User\UserLevelService;
use Database\Seeders\DailyMissionSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DailyMissionHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp() : void
    {
        parent::setUp();
        Cache::flush();
        (new DailyMissionSeeder)->run();
    }

    public function test_admin_overview_has_completion_rates_and_no_player_identity() : void
    {
        $admin = User::factory()->create();
        $admin->givePermissionTo(Permission::firstOrCreate(['name' => 'users.view', 'guard_name' => 'web']));
        $u = User::factory()->create();
        app(DailyMissionService::class)->recordParticipation($u, true);

        $r = $this->actingAs($admin)->getJson('/admin/missions/overview');

        $r->assertOk()->assertJsonPath('totals.players', 1)->assertJsonPath('totals.completed', 1);
        $win = collect($r->json('missions'))->firstWhere('code', 'win_1_game');
        $this->assertSame(100.0, (float) $win['completion_pct']);
        $this->assertSame(150, $win['xp_granted']);
        $this->assertStringNotContainsString($u->email, $r->getContent());
        $this->actingAs($u)->getJson('/admin/missions/overview')->assertStatus(403);
    }

    public function test_definitions_cache_is_invalidated_on_change() : void
    {
        $this->assertSame(75, DailyMission::activeCached()->firstWhere('code', 'play_3_games')->xp_reward);

        DailyMission::where('code', 'play_3_games')->first()->update(['xp_reward' => 100]);

        $this->assertSame(100, DailyMission::activeCached()->firstWhere('code', 'play_3_games')->xp_reward);
    }

    public function test_one_failing_mission_does_not_stop_the_others() : void
    {
        DailyMission::query()->update(['target' => 1]);
        Cache::flush();

        $calls = 0;
        $levels = $this->mock(UserLevelService::class);
        $levels->shouldReceive('addXpToUser')->andReturnUsing(function() use (&$calls) {
            if (++$calls === 1) {
                throw new RuntimeException('fallo simulado al dar XP');
            }

            return ['success' => true];
        });

        $u = User::factory()->create();
        app(DailyMissionService::class)->recordParticipation($u, true); // no debe lanzar

        // Las dos misiones se intentaron: la primera falló (y se deshizo), la segunda se completó.
        $this->assertSame(2, $calls);
        $this->assertSame(1, UserDailyMissionProgress::where('user_id', $u->id)->whereNotNull('completed_at')->count());
    }

    public function test_progress_row_race_does_not_lose_the_participation() : void
    {
        $u = User::factory()->create();
        $mission = DailyMission::where('code', 'play_3_games')->first();
        // Otra petición ya creó la fila: se reutiliza en lugar de chocar con el índice único.
        UserDailyMissionProgress::create(['user_id' => $u->id, 'daily_mission_id' => $mission->id, 'date' => now()->toDateString(), 'progress' => 1]);

        app(DailyMissionService::class)->recordParticipation($u, false);

        $this->assertSame(2, (int) UserDailyMissionProgress::where('user_id', $u->id)->where('daily_mission_id', $mission->id)->value('progress'));
        $this->assertSame(1, UserDailyMissionProgress::where('user_id', $u->id)->where('daily_mission_id', $mission->id)->count());
    }

    public function test_prune_command_removes_only_old_rows() : void
    {
        config(['missions.prune_days' => 30]);
        $u = User::factory()->create();
        $m = DailyMission::first();
        UserDailyMissionProgress::create(['user_id' => $u->id, 'daily_mission_id' => $m->id, 'date' => now()->subDays(40)->toDateString(), 'progress' => 1]);
        UserDailyMissionProgress::create(['user_id' => $u->id, 'daily_mission_id' => $m->id, 'date' => now()->subDays(2)->toDateString(), 'progress' => 1]);

        $this->artisan('missions:prune')->assertExitCode(0);

        $this->assertSame(1, UserDailyMissionProgress::count());
        $this->assertSame(now()->subDays(2)->toDateString(), UserDailyMissionProgress::first()->date->toDateString());
    }

    public function test_repeated_xp_grants_on_same_user_instance_accumulate() : void
    {
        $u = User::factory()->create();
        $levels = app(UserLevelService::class);

        $levels->addXpToUser($u, 150, 'a');
        $levels->addXpToUser($u, 75, 'b');

        // Antes: dos filas en user_levels (150 y 75) y el XP quedaba repartido o se perdía.
        $this->assertSame(1, UserLevel::where('user_id', $u->id)->count());
        $this->assertSame(225, (int) UserLevel::where('user_id', $u->id)->value('total_xp'));
    }

    public function test_today_status_uses_one_query_after_warmup() : void
    {
        $u = User::factory()->create();
        $svc = app(DailyMissionService::class);
        $svc->todayStatus($u); // calienta la caché de definiciones

        DB::enableQueryLog();
        $svc->todayStatus($u);

        $this->assertCount(1, DB::getQueryLog());
    }

    public function test_user_levels_has_unique_index_per_user() : void
    {
        $u = User::factory()->create();
        UserLevel::createForUser($u);

        $this->expectException(UniqueConstraintViolationException::class);
        UserLevel::createForUser($u);
    }

    public function test_win_counts_for_both_missions_and_xp_is_granted_once() : void
    {
        $u = User::factory()->create();
        $svc = app(DailyMissionService::class);

        $svc->recordParticipation($u, true);
        $svc->recordParticipation($u, true); // la misión de ganar ya está completa: no vuelve a dar XP
        $svc->recordParticipation($u, false); // tercera partida: completa play_3_games

        $this->assertSame(2, UserDailyMissionProgress::where('user_id', $u->id)->whereNotNull('completed_at')->count());
        $this->assertSame(75 + 150, (int) UserLevel::where('user_id', $u->id)->value('total_xp'));
    }
}
