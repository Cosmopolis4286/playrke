<?php

namespace Tests\Feature\Referrals;

use App\Listeners\AwardReferralXpOnVerifiedListener;
use App\Models\ReferralXpAward;
use App\Models\User;
use App\Models\UserSecurityEvent;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ReferralHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_award_foreign_keys_keep_the_audit_row_when_a_user_is_deleted() : void
    {
        // (la suite desactiva FOREIGN_KEY_CHECKS, así que se comprueba la regla del esquema, no el borrado)
        $rules = DB::table('information_schema.referential_constraints')
            ->where('constraint_schema', DB::getDatabaseName())->where('table_name', 'referral_xp_awards')
            ->whereIn('constraint_name', ['referral_xp_awards_referrer_id_foreign', 'referral_xp_awards_referred_user_id_foreign'])
            ->selectRaw('delete_rule AS rule')->orderBy('constraint_name')->get()->pluck('rule')->all();

        $this->assertSame(['SET NULL', 'SET NULL'], $rules);
    }

    public function test_award_is_idempotent_per_referred_user() : void
    {
        [$referrer, $referred] = $this->pair();

        $this->verify($referred);
        $this->verify($referred);

        $this->assertSame(1, ReferralXpAward::where('referred_user_id', $referred->id)->count());
        $this->assertSame(500, $this->xp($referrer));
    }

    public function test_daily_cap_counts_awards() : void
    {
        $referrer = User::factory()->create(['status' => 'ACTIVE', 'registration_ip' => '1.1.1.1']);
        for ($i = 0; $i < 12; $i++) {
            $referred = User::factory()->create(['referred_by_user_id' => $referrer->id, 'registration_ip' => "2.2.2.{$i}"]);
            $this->verify($referred);
        }

        $this->assertSame(10, ReferralXpAward::where('referrer_id', $referrer->id)->count());
        $this->assertSame(5000, $this->xp($referrer));
    }

    public function test_inactive_referrer_gets_nothing() : void
    {
        [$referrer, $referred] = $this->pair();
        $referrer->update(['status' => 'SUSPENDED']);

        $this->verify($referred);

        $this->assertSame(0, ReferralXpAward::count());
    }

    public function test_link_does_not_reveal_whether_a_code_exists() : void
    {
        $real = User::factory()->create(['referral_code' => 'ABCD1234']);

        $r1 = $this->get('/referrals/r/ABCD1234');
        $r2 = $this->get('/referrals/r/ZZZZ9999');

        $r1->assertRedirect('/register');
        $r2->assertRedirect('/register');
        $this->assertNotNull($r1->getCookie('referral', false));
        $this->assertNotNull($r2->getCookie('referral', false));

        $this->get('/referrals/r/' . str_repeat('A', 40))->assertRedirect('/register')->assertCookieMissing('referral');
    }

    public function test_overview_is_consistent_and_exposes_review_queue() : void
    {
        [$referrer, $referred] = $this->pair('9.9.9.9', '9.9.9.9');
        $this->verify($referred);
        [, $other] = $this->pair('1.2.3.4', '5.6.7.8');
        $this->verify($other);

        $res = $this->actingAs($this->admin('users.view'))->getJson('/admin/referrals/overview')->assertOk();
        $this->assertSame(2, $res->json('totals.referred'));
        $this->assertSame(1, $res->json('totals.rewarded'));
        $this->assertSame(1, $res->json('totals.under_review'));
        $this->assertSame(1, $res->json('pending_review'));
        $this->assertNotEmpty($res->json('by_day'));

        $list = $this->actingAs($this->admin('users.view'))->getJson('/admin/referrals/awards?status=pending_review')->assertOk();
        $this->assertCount(1, $list->json('data'));
    }

    public function test_rejecting_a_review_gives_no_xp() : void
    {
        [$referrer, $referred] = $this->pair('9.9.9.9', '9.9.9.9');
        $this->verify($referred);
        $award = ReferralXpAward::first();

        $this->actingAs($this->admin('users.manage'))->postJson("/admin/referrals/awards/{$award->id}/reject", ['reason' => 'granja'])->assertOk();

        $this->assertSame('rejected', $award->fresh()->review_status);
        $this->assertSame(0, $this->xp($referrer));
    }

    public function test_revoke_can_drop_a_level_but_never_below_zero() : void
    {
        $referrer = User::factory()->create(['status' => 'ACTIVE']);
        $level = $referrer->getOrCreateLevel();
        $level->addXp(1200); // sube a nivel 2 (1000 por nivel 1)
        $this->assertSame(2, $level->fresh()->current_level);

        $level->removeXp(500);
        $fresh = $level->fresh();
        $this->assertSame(1, $fresh->current_level);
        $this->assertSame(700, $fresh->total_xp);
        $this->assertGreaterThanOrEqual(0, $fresh->current_xp);

        $level->removeXp(99999);
        $this->assertSame(0, $level->fresh()->total_xp);
        $this->assertSame(0, $level->fresh()->current_xp);
    }

    public function test_revoke_subtracts_xp_once_and_records_event() : void
    {
        [$referrer, $referred] = $this->pair();
        $this->verify($referred);
        $award = ReferralXpAward::first();
        $manager = $this->admin('users.manage');

        $this->actingAs($manager)->postJson("/admin/referrals/awards/{$award->id}/revoke", [])->assertStatus(422); // motivo obligatorio
        $this->actingAs($manager)->postJson("/admin/referrals/awards/{$award->id}/revoke", ['reason' => 'multicuenta'])->assertOk();

        $this->assertNotNull($award->fresh()->revoked_at);
        $this->assertSame(0, $this->xp($referrer));
        $this->assertSame(1, UserSecurityEvent::where('user_id', $referrer->id)->where('event', UserSecurityEvent::REFERRAL_AWARD_REVOKED)->count());

        $this->actingAs($manager)->postJson("/admin/referrals/awards/{$award->id}/revoke", ['reason' => 'otra vez'])->assertStatus(422);
        $this->assertSame(0, $this->xp($referrer));
    }

    public function test_same_ip_goes_to_review_without_xp_and_admin_decides() : void
    {
        [$referrer, $referred] = $this->pair('9.9.9.9', '9.9.9.9');
        $this->verify($referred);

        $award = ReferralXpAward::first();
        $this->assertSame('pending_review', $award->review_status);
        $this->assertSame(0, $this->xp($referrer));

        $viewer = $this->admin('users.view');
        $this->actingAs($viewer)->postJson("/admin/referrals/awards/{$award->id}/approve")->assertStatus(403);

        $manager = $this->admin('users.view', 'users.manage');
        $this->actingAs($manager)->postJson("/admin/referrals/awards/{$award->id}/approve")->assertOk();
        $this->assertSame('granted', $award->fresh()->review_status);
        $this->assertSame(500, $this->xp($referrer));

        // segunda decisión sobre el mismo premio: ya no está en revisión
        $this->actingAs($manager)->postJson("/admin/referrals/awards/{$award->id}/reject")->assertStatus(422);
        $this->assertSame(500, $this->xp($referrer));
    }

    public function test_summary_hides_real_names_paginates_and_reports_status() : void
    {
        $referrer = User::factory()->create(['status' => 'ACTIVE', 'registration_ip' => '1.1.1.1']);
        $a = User::factory()->create(['referred_by_user_id' => $referrer->id, 'first_name' => 'Secreto', 'last_name' => 'Apellido', 'registration_ip' => '3.3.3.3', 'email_verified_at' => null]);
        $b = User::factory()->create(['referred_by_user_id' => $referrer->id, 'registration_ip' => '4.4.4.4']);
        $this->verify($b);

        $res = $this->actingAs($referrer)->getJson('/profile/referrals?per_page=1')->assertOk();
        $this->assertStringNotContainsString('Secreto', $res->getContent());
        $this->assertStringNotContainsString('full_name', $res->getContent());
        $this->assertTrue($res->json('has_more'));
        $this->assertSame(2, $res->json('summary.total'));
        $this->assertSame(1, $res->json('summary.rewarded'));
        $this->assertSame(500, $res->json('summary.xp'));

        $all = $this->actingAs($referrer)->getJson('/profile/referrals')->json('referrals');
        $byUser = collect($all)->keyBy('username');
        $this->assertSame('rewarded', $byUser[$b->username]['status']);
        $this->assertSame('registered', $byUser[$a->username]['status']);
    }

    private function admin(string ...$perms) : User
    {
        $admin = User::factory()->create();
        foreach ($perms as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
            $admin->givePermissionTo($p);
        }

        return $admin;
    }

    private function pair(?string $referrerIp = '1.1.1.1', ?string $referredIp = '2.2.2.2') : array
    {
        $referrer = User::factory()->create(['status' => 'ACTIVE', 'registration_ip' => $referrerIp]);
        $referred = User::factory()->create(['referred_by_user_id' => $referrer->id, 'registration_ip' => $referredIp]);

        return [$referrer, $referred];
    }

    private function verify(User $u) : void
    {
        app(AwardReferralXpOnVerifiedListener::class)->handle(new Verified($u));
    }

    private function xp(User $u) : int
    {
        return (int) ($u->fresh()->getOrCreateLevel()->total_xp);
    }
}
