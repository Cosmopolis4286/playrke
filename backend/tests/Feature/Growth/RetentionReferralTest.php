<?php

namespace Tests\Feature\Growth;

use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletMovement;
use App\Models\Currency;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class RetentionReferralTest extends TestCase
{
    use DatabaseTransactions;

    private function admin() : User
    {
        Permission::firstOrCreate(['name' => 'users.view', 'guard_name' => 'web']);
        $admin = User::factory()->create(['is_system_account' => false]);
        $admin->givePermissionTo('users.view');

        return $admin;
    }

    private function playerRegisteredDaysAgo(int $days) : User
    {
        $u = User::factory()->create(['is_system_account' => false]);
        DB::table('users')->where('id', $u->id)->update(['created_at' => now()->subDays($days)]);

        return $u;
    }

    public function test_cohort_retention_uses_exact_day_and_only_eligible_users() : void
    {
        $a = $this->playerRegisteredDaysAgo(10);
        $b = $this->playerRegisteredDaysAgo(10);
        $c = $this->playerRegisteredDaysAgo(0); // aún no elegible para D1
        $reg = now()->subDays(10)->toDateString();
        DB::table('user_activity_days')->insert([
            ['user_id' => $a->id, 'activity_date' => now()->subDays(9)->toDateString()],  // D1
            ['user_id' => $a->id, 'activity_date' => now()->subDays(3)->toDateString()],  // D7
            ['user_id' => $b->id, 'activity_date' => now()->subDays(8)->toDateString()],  // D2: no cuenta como D1
        ]);

        $res = $this->actingAs($this->admin())->getJson('/admin/retention?from=' . now()->subDays(12)->toDateString())->assertOk();
        $cohort = collect($res->json('cohorts'))->first(fn ($c) => $c['d7']['eligible'] >= 2);
        $this->assertNotNull($cohort);
        $this->assertSame(1, $cohort['d1']['retained']);
        $this->assertEquals(50.0, $cohort['d1']['pct']);
        $this->assertSame(1, $cohort['d7']['retained']);
        $this->assertSame(0, $cohort['d30']['eligible']);
        $this->assertNull($cohort['d30']['pct']);
        $this->assertNotNull($c);
        $this->assertNotEmpty($reg);
    }

    public function test_activity_command_registers_player_movements_once() : void
    {
        $cur = Currency::firstOrCreate(['iso_code' => 'ZZA'], ['name' => 'Test', 'type' => 'FIAT', 'decimal_places' => 2]);
        $p = User::factory()->create();
        $w = Wallet::create(['user_id' => $p->id, 'currency_id' => $cur->id, 'balance' => 0, 'status' => 'ACTIVE']);
        $mk = fn (string $type, string $ref) => WalletMovement::create([
            'wallet_id' => $w->id, 'user_id' => $p->id, 'type' => $type, 'status' => 'COMPLETED',
            'amount' => 1, 'balance_before' => 0, 'balance_after' => 0, 'description' => 'x', 'reference_id' => $ref,
        ]);
        $mk('PURCHASE', 'A1');
        $mk('RKE_COMMISSION', 'A2'); // no es acción del jugador

        $day = now()->toDateString();
        $this->artisan('metrics:snapshot-user-activity', ['--date' => $day])->assertExitCode(0);
        $this->artisan('metrics:snapshot-user-activity', ['--date' => $day])->assertExitCode(0);

        $this->assertSame(1, DB::table('user_activity_days')->where('user_id', $p->id)->count());
    }

    public function test_login_marks_the_activity_day() : void
    {
        $u = User::factory()->create(['status' => 'ACTIVE']);
        $this->postJson('/login', ['login' => $u->username, 'password' => 'password'])->assertOk();

        $this->assertTrue(DB::table('user_activity_days')->where('user_id', $u->id)->where('activity_date', now()->toDateString())->exists());
    }

    public function test_referral_overview_counts_funnel_and_flags_same_ip() : void
    {
        $referrer = User::factory()->create(['is_system_account' => false]);
        DB::table('users')->where('id', $referrer->id)->update(['registration_ip' => '10.9.9.9']);
        $r1 = User::factory()->create(['is_system_account' => false, 'referred_by_user_id' => $referrer->id, 'email_verified_at' => now()]);
        $r2 = User::factory()->create(['is_system_account' => false, 'referred_by_user_id' => $referrer->id, 'email_verified_at' => null]);
        DB::table('users')->where('id', $r1->id)->update(['first_deposit_at' => now(), 'registration_ip' => '10.1.1.1']);
        DB::table('users')->where('id', $r2->id)->update(['registration_ip' => '10.9.9.9']);

        $res = $this->actingAs($this->admin())->getJson('/admin/referrals/overview')->assertOk();
        $res->assertJsonPath('totals.referred', 2)->assertJsonPath('totals.verified', 1)->assertJsonPath('totals.depositors', 1)
            ->assertJsonPath('totals.same_ip', 1)->assertJsonPath('referrers.0.username', $referrer->username)
            ->assertJsonPath('referrers.0.suspicious', true);

        $this->actingAs(User::factory()->create())->getJson('/admin/retention')->assertStatus(403);
    }
}
