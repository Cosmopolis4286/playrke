<?php

namespace Tests\Feature\Levels;

use App\Models\Achievement;
use App\Models\User;
use App\Models\UserLevel;
use App\Models\XpTransaction;
use App\Services\User\UserLevelService;
use Database\Seeders\AchievementSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class XpHardeningTest extends TestCase
{
    use RefreshDatabase;

    private UserLevelService $levels;

    protected function setUp() : void
    {
        parent::setUp();
        Cache::flush();
        $this->levels = app(UserLevelService::class);
    }

    public function test_achievement_xp_is_recorded_with_its_source() : void
    {
        (new AchievementSeeder)->run();
        $u = User::factory()->create();
        $ach = Achievement::where('xp_reward', '>', 0)->first();

        $ach->unlockForUser($u);

        $this->assertSame('achievement', XpTransaction::where('user_id', $u->id)->value('source'));
    }

    public function test_admin_overview_and_history() : void
    {
        $admin = $this->admin();
        $u = User::factory()->create();
        $this->levels->addXpToUser($u, 300, 'Victoria en bingo', XpTransaction::SOURCE_GAME);

        $o = $this->actingAs($admin)->getJson('/admin/xp/overview');
        $o->assertOk()->assertJsonPath('totals.xp_granted', 300);
        $this->assertStringNotContainsString($u->email, $o->getContent());

        $h = $this->actingAs($admin)->getJson('/admin/xp/history?username=' . $u->username);
        $h->assertOk()->assertJsonPath('total_xp', 300)->assertJsonPath('transactions.0.source', 'game');
        $this->assertStringNotContainsString($u->email, $h->getContent());

        $this->actingAs($admin)->getJson('/admin/xp/history?username=nadie_existe')->assertStatus(404);
        $this->actingAs($u)->getJson('/admin/xp/overview')->assertStatus(403);
    }

    public function test_daily_cap_limits_a_source_when_configured() : void
    {
        config(['levels.daily_cap_by_source' => ['game' => 150]]);
        $u = User::factory()->create();

        $this->levels->addXpToUser($u, 100, null, 'game');
        $second = $this->levels->addXpToUser($u, 100, null, 'game'); // solo caben 50
        $third = $this->levels->addXpToUser($u, 100, null, 'game');
        $other = $this->levels->addXpToUser($u, 100, null, 'mission'); // otro origen sin tope

        $this->assertSame(50, $second['xp_added']);
        $this->assertFalse($third['success']);
        $this->assertTrue($other['success']);
        $this->assertSame(250, (int) UserLevel::where('user_id', $u->id)->value('total_xp'));
    }

    public function test_grants_are_recorded_in_the_ledger_with_running_total() : void
    {
        $u = User::factory()->create();

        $this->levels->addXpToUser($u, 100, 'Victoria', XpTransaction::SOURCE_GAME);
        $this->levels->addXpToUser($u, 50, 'Misión', XpTransaction::SOURCE_MISSION);

        $rows = XpTransaction::where('user_id', $u->id)->orderBy('id')->get();
        $this->assertSame([100, 50], $rows->pluck('amount')->all());
        $this->assertSame(['game', 'mission'], $rows->pluck('source')->all());
        $this->assertSame([100, 150], $rows->pluck('total_after')->all());
    }

    public function test_leaderboard_exposes_only_username_and_level() : void
    {
        $u = User::factory()->create(['first_name' => 'Nombre', 'last_name' => 'Secreto']);
        $this->levels->addXpToUser($u, 500, null);

        $board = $this->levels->getLeaderboard(5);

        $this->assertSame([['username' => $u->username, 'level' => 1, 'total_xp' => 500]], $board);
    }

    public function test_max_level_stops_leveling_but_keeps_total() : void
    {
        config(['levels.max_level' => 3]);
        $u = User::factory()->create();

        $r = $this->levels->addXpToUser($u, 1_000_000, null);

        $this->assertSame(3, $r['new_level']);
        $this->assertSame(1_000_000, $r['total_xp']);
    }

    public function test_no_cap_by_default() : void
    {
        $u = User::factory()->create();
        foreach (range(1, 5) as $_) {
            $this->assertTrue($this->levels->addXpToUser($u, 10000, null, 'game')['success']);
        }
    }

    public function test_profile_level_endpoint_does_not_write() : void
    {
        $u = User::factory()->create();

        $this->actingAs($u)->getJson('/profile/level')->assertOk()->assertJsonPath('data.level', 1);

        $this->assertSame(0, UserLevel::where('user_id', $u->id)->count());
    }

    public function test_prune_removes_only_old_history() : void
    {
        config(['levels.history_days' => 30]);
        $u = User::factory()->create();
        $this->levels->addXpToUser($u, 10, 'reciente');
        $old = XpTransaction::create(['user_id' => $u->id, 'amount' => 5, 'source' => 'other', 'total_after' => 5, 'level_after' => 1]);
        XpTransaction::where('id', $old->id)->update(['created_at' => now()->subDays(60)]);

        $this->artisan('xp:prune')->assertExitCode(0);

        $this->assertSame(1, XpTransaction::count());
        $this->assertSame('reciente', XpTransaction::first()->reason);
    }

    public function test_revert_is_atomic_logged_and_can_drop_level() : void
    {
        $u = User::factory()->create();
        $this->levels->addXpToUser($u, 1200, null); // nivel 2

        $r = $this->levels->revertXp($u->fresh(), 500, 'Premio revertido');

        $this->assertTrue($r['dropped_level']);
        $this->assertSame(1, $r['new_level']);
        $this->assertSame(700, $r['total_xp']);
        $tx = XpTransaction::where('source', XpTransaction::SOURCE_REVERT)->first();
        $this->assertSame(-500, $tx->amount);
        $this->assertSame(700, $tx->total_after);
    }

    public function test_revert_never_goes_below_zero_and_logs_only_what_was_removed() : void
    {
        $u = User::factory()->create();
        $this->levels->addXpToUser($u, 100, null);

        $this->levels->revertXp($u->fresh(), 5000, 'x');

        $this->assertSame(0, (int) UserLevel::where('user_id', $u->id)->value('total_xp'));
        $this->assertSame(-100, XpTransaction::where('source', 'revert')->value('amount'));
    }

    public function test_stale_user_instances_do_not_overwrite_each_other() : void
    {
        $u = User::factory()->create();
        $this->levels->addXpToUser($u, 10, null);

        // Dos instancias cargadas antes de cualquier grant (lo que pasa con procesos paralelos).
        $a = User::find($u->id);
        $b = User::find($u->id);
        $a->load('userLevel');
        $b->load('userLevel');

        $this->levels->addXpToUser($a, 100, null);
        $this->levels->addXpToUser($b, 200, null);

        $this->assertSame(310, (int) UserLevel::where('user_id', $u->id)->value('total_xp'));
    }

    public function test_total_xp_beyond_32_bits_is_stored() : void
    {
        $u = User::factory()->create();

        $r = $this->levels->addXpToUser($u, 3_000_000_000, null);

        $this->assertTrue($r['success']);
        $this->assertSame(3_000_000_000, (int) UserLevel::where('user_id', $u->id)->value('total_xp'));
    }

    private function admin() : User
    {
        $a = User::factory()->create();
        $a->givePermissionTo(Permission::firstOrCreate(['name' => 'users.view', 'guard_name' => 'web']));

        return $a;
    }
}
