<?php

namespace Tests\Feature\Growth;

use App\Domains\Wallet\Models\Wallet;
use App\Models\Currency;
use App\Models\KycDocument;
use App\Models\User;
use App\Models\WalletDailySnapshot;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class WalletSnapshotAndSlaTest extends TestCase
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

    public function test_snapshot_command_sums_per_currency_and_is_idempotent() : void
    {
        $cur = Currency::firstOrCreate(['iso_code' => 'ZZT'], ['name' => 'Test', 'type' => 'FIAT', 'decimal_places' => 2]);
        $a = User::factory()->create();
        $b = User::factory()->create();
        Wallet::create(['user_id' => $a->id, 'currency_id' => $cur->id, 'balance' => 10.5, 'bonus_balance' => 2, 'status' => 'ACTIVE']);
        Wallet::create(['user_id' => $b->id, 'currency_id' => $cur->id, 'balance' => 0, 'status' => 'ACTIVE']);

        $this->artisan('wallet:snapshot-balances', ['--date' => '2026-01-05'])->assertExitCode(0);
        $this->artisan('wallet:snapshot-balances', ['--date' => '2026-01-05'])->assertExitCode(0);

        $snap = WalletDailySnapshot::where('currency_id', $cur->id)->get();
        $this->assertCount(1, $snap);
        $this->assertEquals(10.5, $snap[0]->total_balance);
        $this->assertEquals(2, $snap[0]->total_bonus);
        $this->assertSame(2, $snap[0]->wallets_count);
        $this->assertSame(1, $snap[0]->wallets_with_balance);

        $res = $this->actingAs($this->adminWith('wallet.movements.manage'))
            ->getJson('/admin/wallets/liability?from=2026-01-01&to=2026-01-31')->assertOk();
        $series = collect($res->json('series'))->firstWhere('currency', 'ZZT');
        $this->assertEquals(10.5, $series['latest']['balance']);
        $this->assertCount(1, $series['days']);

        $this->actingAs(User::factory()->create())->getJson('/admin/wallets/liability')->assertStatus(403);
    }

    public function test_review_sla_reports_times_and_rejection_codes() : void
    {
        $u = User::factory()->create();
        $mk = fn (string $status, int $hours, ?string $code = null) => KycDocument::create([
            'user_id' => $u->id, 'document_type' => 'dni', 'document_number' => 'X' . $hours . $status,
            'front_path' => 'f', 'status' => $status, 'rejection_code' => $code,
            'reviewed_at' => $status === 'pending' ? null : now()->subHours(1),
        ]);
        $docs = [$mk('approved', 2), $mk('rejected', 30, 'blurry'), $mk('pending', 0)];
        foreach ([[0, 2], [1, 30]] as [$i, $h]) {
            DB::table('kyc_documents')->where('id', $docs[$i]->id)->update([
                'created_at' => now()->subHours(1 + $h), 'reviewed_at' => now()->subHours(1),
            ]);
        }

        $res = $this->actingAs($this->adminWith('kyc.view'))->getJson('/admin/review-sla')->assertOk();
        $kyc = $res->json('kyc');
        $this->assertSame(3, $kyc['submitted']);
        $this->assertSame(1, $kyc['pending_now']);
        $this->assertEquals(50.0, $kyc['within_sla_pct']);
        $this->assertEquals(16.0, $kyc['avg_hours']);
        $this->assertSame(1, collect($kyc['rejection_codes'])->firstWhere('code', 'blurry')['count']);
        $this->assertCount(2, $res->json('movements'));
    }

    public function test_kyc_reject_stores_a_valid_code_and_falls_back_to_other() : void
    {
        $admin = $this->adminWith('kyc.view', 'kyc.manage');
        $u = User::factory()->create();
        $mk = fn (string $n) => KycDocument::create(['user_id' => $u->id, 'document_type' => 'dni', 'document_number' => $n, 'front_path' => 'f', 'status' => 'pending']);
        $d1 = $mk('A1');
        $d2 = $mk('A2');

        $this->actingAs($admin)->postJson("/admin/kyc/{$d1->getRouteKey()}/reject", ['reason' => 'borrosa', 'reason_code' => 'blurry'])->assertOk();
        $this->actingAs($admin)->postJson("/admin/kyc/{$d2->getRouteKey()}/reject", ['reason' => 'x', 'reason_code' => 'inventado'])->assertStatus(422);
        $this->actingAs($admin)->postJson("/admin/kyc/{$d2->getRouteKey()}/reject", ['reason' => 'x'])->assertOk();

        $this->assertSame('blurry', $d1->fresh()->rejection_code);
        $this->assertSame('other', $d2->fresh()->rejection_code);
    }
}
