<?php

namespace Tests\Feature\Growth;

use App\Models\AntiCheat\AntiCheatFlag;
use App\Models\AntiCheat\UserSuspension;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class OutcomesMetricsTest extends TestCase
{
    use DatabaseTransactions;

    private function adminWith(string ...$perms) : User
    {
        $admin = User::factory()->create();
        foreach ($perms as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
            $admin->givePermissionTo($p);
        }

        return $admin;
    }

    public function test_notification_rollup_counts_sent_read_and_time_to_read() : void
    {
        $u = User::factory()->create();
        $mk = fn (bool $read, int $minutes) => Notification::create([
            'user_id' => $u->id, 'type' => 'zz_test', 'title' => 't', 'message' => 'm', 'data' => [],
            'is_read' => $read, 'read_at' => $read ? now()->addMinutes($minutes) : null,
        ]);
        $mk(true, 10);
        $mk(true, 20);
        $mk(false, 0);

        $this->artisan('notifications:rollup-stats')->assertExitCode(0);
        $this->artisan('notifications:rollup-stats')->assertExitCode(0);

        $res = $this->actingAs($this->adminWith('users.view'))->getJson('/admin/notifications/stats')->assertOk();
        $row = collect($res->json('by_type'))->firstWhere('type', 'zz_test');
        $this->assertSame(3, $row['sent']);
        $this->assertSame(2, $row['read']);
        $this->assertEquals(66.7, $row['read_pct']);
        $this->assertEquals(15.0, $row['avg_minutes_to_read']);
        $this->actingAs(User::factory()->create())->getJson('/admin/notifications/stats')->assertStatus(403);
    }

    public function test_anticheat_outcomes_and_false_positive_rate() : void
    {
        $admin = $this->adminWith('anticheat.view', 'anticheat.manage');
        $p = User::factory()->create();
        AntiCheatFlag::create(['user_id' => $p->id, 'game_slug' => 'bingo', 'signal_type' => 'INSTANT_RESPONSE', 'severity' => 3, 'triggered_suspension' => true]);
        AntiCheatFlag::create(['user_id' => $p->id, 'game_slug' => 'trivia', 'signal_type' => 'OTHER', 'severity' => 1, 'triggered_suspension' => false]);
        $s1 = UserSuspension::create(['user_id' => $p->id, 'origin' => 'anti_cheat', 'reason' => 'x']);
        $s2 = UserSuspension::create(['user_id' => $p->id, 'origin' => 'manual_admin', 'reason' => 'y']);
        $s3 = UserSuspension::create(['user_id' => $p->id, 'origin' => 'anti_cheat', 'reason' => 'z']);

        $this->actingAs($admin)->postJson("/admin/anticheat/suspensions/{$s1->id}/resolve", ['notes' => 'ok', 'outcome' => 'false_positive'])->assertOk();
        $this->actingAs($admin)->postJson("/admin/anticheat/suspensions/{$s2->id}/resolve", ['notes' => 'ok', 'outcome' => 'confirmed'])->assertOk();
        $this->actingAs($admin)->postJson("/admin/anticheat/suspensions/{$s3->id}/resolve", ['notes' => 'ok', 'outcome' => 'inventado'])->assertStatus(422);

        $res = $this->actingAs($admin)->getJson('/admin/anticheat/outcomes')->assertOk();
        $res->assertJsonPath('flags.total', 2)->assertJsonPath('flags.triggered_suspension', 1)
            ->assertJsonPath('suspensions.created', 3)->assertJsonPath('suspensions.resolved', 2)->assertJsonPath('suspensions.active_now', 1);
        $this->assertEquals(50.0, $res->json('suspensions.false_positive_pct'));
        $this->assertSame('Respuesta instantánea sospechosa', $res->json('flags.by_signal.0.label'));
    }

    public function test_marketplace_outcomes_reports_sale_conversion_and_fees() : void
    {
        $admin = $this->adminWith('marketplace.manage');
        $cur = \App\Models\Currency::firstOrCreate(['iso_code' => 'ZZM'], ['name' => 'T', 'type' => 'FIAT', 'decimal_places' => 2]);
        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $now = now();
        $def = \App\Domains\Marketplace\Inventory\Models\AssetDefinition::create([
            'code' => 'ZZ_OUTCOMES_' . uniqid(), 'name' => 'x',
            'category' => \App\Domains\Marketplace\Inventory\Models\AssetDefinition::CATEGORY_COSMETIC, 'stackable' => true,
            'tradable' => true, 'transferable' => true, 'consumable' => false,
            'marketplace_enabled' => true, 'status' => \App\Domains\Marketplace\Inventory\Models\AssetDefinition::STATUS_ACTIVE,
        ]);
        $asset = \App\Domains\Marketplace\Inventory\Models\PlayerAsset::create([
            'asset_definition_id' => $def->id, 'owner_id' => $seller->id, 'quantity' => 5,
            'status' => \App\Domains\Marketplace\Inventory\Models\PlayerAsset::STATUS_AVAILABLE, 'acquired_via' => 'ADMIN_GRANT',
        ]);
        $base = fn (string $status) => [
            'id' => \App\Models\Role::generateSnowflakeId(), 'seller_id' => $seller->id, 'player_asset_id' => $asset->id,
            'quantity' => 1, 'price' => 10, 'currency_id' => $cur->id, 'status' => $status, 'created_at' => $now, 'updated_at' => $now,
        ];
        $listing = $base('SOLD');
        DB::table('marketplace_listings')->insert([$listing, $base('EXPIRED')]);
        $orderId = \App\Models\Role::generateSnowflakeId();
        DB::table('marketplace_orders')->insert([[
            'id' => $orderId, 'listing_id' => $listing['id'], 'buyer_id' => $buyer->id, 'quantity' => 1, 'price' => 10,
            'fee_amount' => 1, 'status' => 'COMPLETED', 'created_at' => $now, 'updated_at' => $now,
        ]]);
        DB::table('escrows')->insert([[
            'id' => \App\Models\Role::generateSnowflakeId(), 'order_id' => $orderId, 'buyer_id' => $buyer->id, 'seller_id' => $seller->id,
            'player_asset_id' => $asset->id, 'quantity' => 1, 'amount' => 10, 'fee_amount' => 1, 'seller_amount' => 9,
            'currency_id' => $cur->id, 'status' => 'RELEASED', 'expires_at' => $now->copy()->addDay(), 'created_at' => $now, 'updated_at' => $now,
        ]]);

        $res = $this->actingAs($admin)->getJson('/admin/marketplace/outcomes')->assertOk();
        $res->assertJsonPath('listings.created', 2)->assertJsonPath('listings.sold_pct', 50)->assertJsonPath('escrows.total', 1);
        $trade = collect($res->json('trades'))->firstWhere('currency', 'ZZM');
        $this->assertEquals(1.0, $trade['fees']);
    }
}
