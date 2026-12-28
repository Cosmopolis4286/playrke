<?php

namespace Tests\Feature\Achievements;

use App\Models\Achievement;
use App\Models\GameParticipation;
use App\Models\User;
use App\Services\AchievementService;
use Database\Seeders\AchievementSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AchievementHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp() : void
    {
        parent::setUp();
        Cache::flush();
        (new AchievementSeeder)->run();
    }

    public function test_admin_overview_counts_unlocks_without_identifying_players() : void
    {
        $admin = User::factory()->create();
        $admin->givePermissionTo(\Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'users.view', 'guard_name' => 'web']));
        $u = User::factory()->create();
        $this->play($u, 1);
        app(AchievementService::class)->checkAndUnlockAchievements($u->fresh());

        $r = $this->actingAs($admin)->getJson('/admin/achievements/overview');

        $r->assertOk()->assertJsonPath('players', 1)->assertJsonPath('totals.users_with_any', 1);
        $row = collect($r->json('achievements'))->firstWhere('code', 'first_game');
        $this->assertSame(1, $row['unlocked']);
        $this->assertStringNotContainsString($u->email, $r->getContent());
        $this->actingAs($u)->getJson('/admin/achievements/overview')->assertStatus(403);
    }

    public function test_check_uses_few_queries() : void
    {
        $u = User::factory()->create();
        $this->play($u, 3);
        app(AchievementService::class)->checkAndUnlockAchievements($u->fresh()); // desbloquea first_game
        $fresh = $u->fresh();

        DB::enableQueryLog();
        $result = app(AchievementService::class)->checkAndUnlockAchievements($fresh);
        $count = count(DB::getQueryLog());

        // Antes: 14 consultas por chequeo sin desbloqueos (una por logro y métrica). Ahora: ids desbloqueados,
        // definiciones (caché), participaciones y logros por referidos/nivel/ganancias, cada una una sola vez.
        fwrite(STDERR, "Q=$count\n");
        $this->assertSame([], $result);
        $this->assertLessThanOrEqual(8, $count);
    }

    public function test_unlock_is_idempotent_and_xp_is_granted_once() : void
    {
        $u = User::factory()->create();
        $ach = Achievement::where('xp_reward', '>', 0)->first();

        $first = $ach->unlockForUser($u);
        $second = $ach->unlockForUser($u);

        $this->assertNotNull($first);
        $this->assertNull($second);
        $this->assertSame(1, DB::table('user_achievements')->where('user_id', $u->id)->count());
        $this->assertSame($ach->xp_reward, (int) $u->fresh()->userLevel->total_xp);
    }

    public function test_unlocked_all_and_unseen_endpoints_work() : void
    {
        $u = User::factory()->create();
        $this->play($u, 1);
        app(AchievementService::class)->checkAndUnlockAchievements($u->fresh());

        $this->actingAs($u)->getJson('/profile/achievements/unlocked')->assertOk()->assertJsonPath('data.0.code', 'first_game');
        $this->actingAs($u)->getJson('/profile/achievements/unseen')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($u)->getJson('/profile/achievements/all')->assertOk()->assertJsonCount(Achievement::count(), 'data');
        $this->actingAs($u)->getJson('/profile/achievements/stats')->assertOk()->assertJsonPath('data.unlocked_count', 1);
    }

    private function play(User $u, int $n, bool $won = false) : void
    {
        for ($i = 0; $i < $n; $i++) {
            GameParticipation::create(['user_id' => $u->id, 'game' => GameParticipation::GAME_BINGO, 'won' => $won, 'xp_awarded' => 0]);
        }
    }
}
