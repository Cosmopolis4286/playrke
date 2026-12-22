<?php

namespace Tests\Feature\Growth;

use App\Models\AcquisitionCost;
use App\Models\User;
use App\Services\Acquisition\SignupAttributionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AcquisitionFunnelTest extends TestCase
{
    use DatabaseTransactions;

    private function admin() : User
    {
        Permission::firstOrCreate(['name' => 'payments.manage', 'guard_name' => 'web']);
        $admin = User::factory()->create(['is_system_account' => false]);
        $admin->givePermissionTo('payments.manage');

        return $admin;
    }

    private function player(string $source, ?string $campaign = null, bool $deposited = false) : User
    {
        $u = User::factory()->create(['is_system_account' => false]);
        DB::table('users')->where('id', $u->id)->update([
            'signup_source' => $source, 'signup_campaign' => $campaign, 'signup_device' => 'mobile',
            'created_at' => now()->subHours(30), 'first_deposit_at' => $deposited ? now() : null,
        ]);

        return $u;
    }

    public function test_attribution_helpers_sanitize_values() : void
    {
        $this->assertSame('facebook-ads', SignupAttributionService::clean('  Facebook Ads!! '));
        $this->assertNull(SignupAttributionService::clean('???'));
        $this->assertSame('google.com', SignupAttributionService::referrerHost('https://www.google.com/search?q=secret'));
        $this->assertNull(SignupAttributionService::referrerHost('not a url with spaces'));
    }

    public function test_first_deposit_is_marked_only_once() : void
    {
        $u = User::factory()->create();
        SignupAttributionService::markFirstDeposit($u->id, now()->subDay());
        $first = $u->fresh()->first_deposit_at;
        SignupAttributionService::markFirstDeposit($u->id, now());

        $this->assertNotNull($first);
        $this->assertEquals($first, $u->fresh()->first_deposit_at);
    }

    public function test_overview_groups_by_source_with_spend_and_deposits() : void
    {
        $this->player('facebook', 'promo-1', true);
        $p2 = $this->player('facebook', 'promo-1');
        $this->player('google');
        $d = User::where('signup_source', 'facebook')->whereNotNull('first_deposit_at')->first();
        AcquisitionCost::create(['source' => 'facebook', 'campaign' => 'promo-1', 'spent_on' => now()->toDateString(), 'amount_usd' => 30]);

        $res = $this->actingAs($this->admin())->getJson('/admin/acquisition/overview')->assertOk();
        $fb = collect($res->json('by_source'))->firstWhere('key', 'facebook');
        $this->assertEquals(2, $fb['registrations']);
        $this->assertEquals(1, $fb['depositors']);
        $this->assertEquals(50.0, $fb['conversion_pct']);
        $this->assertEquals(30.0, $fb['spend']);
        $this->assertEquals(15.0, $fb['cost_per_registration']);
        $this->assertEquals(30.0, $fb['cost_per_depositor']);
        $this->assertSame('promo-1', $res->json('by_campaign.0.campaign'));
        $this->assertEquals(30.0, $res->json('by_campaign.0.spend'));
        $this->assertSame('mobile', $res->json('by_device.0.key'));
        $this->assertNotNull($p2);
        $this->assertNotNull($d);
    }

    public function test_costs_can_be_created_listed_and_deleted_with_permission_only() : void
    {
        $admin = $this->admin();
        $id = $this->actingAs($admin)->postJson('/admin/acquisition/costs', [
            'source' => 'TikTok Ads', 'spent_on' => now()->toDateString(), 'amount_usd' => 12.5,
        ])->assertStatus(201)->json('id');

        $this->actingAs($admin)->getJson('/admin/acquisition/costs')->assertOk()
            ->assertJsonPath('data.0.source', 'tiktok-ads')->assertJsonPath('data.0.amount_usd', 12.5);
        $this->actingAs($admin)->deleteJson("/admin/acquisition/costs/{$id}")->assertOk();
        $this->assertSame(0, AcquisitionCost::count());

        $this->actingAs(User::factory()->create())->getJson('/admin/acquisition/overview')->assertStatus(403);
    }

    public function test_funnel_counts_orders_and_first_deposit_conversion() : void
    {
        $p = $this->player('direct', null, true);
        DB::table('users')->where('id', $p->id)->update(['first_deposit_at' => now()->subHours(10)]);
        $this->player('direct');


        $res = $this->actingAs($this->admin())->getJson('/admin/deposits/funnel')->assertOk();
        $res->assertJsonPath('first_deposit.deposited', 1)->assertJsonPath('first_deposit.registered', 3)
            ->assertJsonPath('first_deposit.conversion_pct', 33.3)->assertJsonPath('first_deposit.within_day', 1);
        $res->assertJsonPath('wallet_deposits.created', 0)->assertJsonPath('product_orders.created', 0);
    }
}
