<?php

namespace Tests\Feature\Kyc;

use App\Models\KycDocument;
use App\Models\User;
use App\Models\UserSecurityEvent;
use App\Services\KycService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class KycHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function tearDown() : void
    {
        foreach (glob(storage_path('app/private/kyc/*')) ?: [] as $dir) {
            if (str_starts_with(basename($dir), 'kt')) {
                array_map('unlink', glob("{$dir}/*") ?: []);
                @rmdir($dir);
            }
        }
        parent::tearDown();
    }

    public function test_approve_only_pending_and_notifies_player() : void
    {
        $user = User::factory()->create();
        $doc = $this->submit($user);
        $admin = $this->admin('kyc.manage');

        $this->actingAs($admin)->postJson("/admin/kyc/{$doc->id}/approve")->assertOk();

        $this->assertSame('VERIFIED', $user->fresh()->kyc_status);
        $this->assertSame(1, DB::table('notifications')->where('user_id', $user->id)->count());
        $this->assertSame(1, UserSecurityEvent::where('user_id', $user->id)->where('event', UserSecurityEvent::KYC_APPROVED)->count());

        // Segunda decisión sobre el mismo documento: rechazada, sin notificación nueva.
        $this->actingAs($admin)->postJson("/admin/kyc/{$doc->id}/reject", ['reason' => 'tarde'])->assertStatus(422);
        $this->assertSame(KycDocument::STATUS_APPROVED, $doc->fresh()->status);
        $this->assertSame(1, DB::table('notifications')->where('user_id', $user->id)->count());
    }

    public function test_cannot_decide_superseded_document_and_rejecting_old_one_keeps_verified_player() : void
    {
        $user = User::factory()->create();
        $old = $this->submit($user);
        $new = $this->submit($user);
        $admin = $this->admin('kyc.manage');

        $this->actingAs($admin)->postJson("/admin/kyc/{$old->id}/approve")->assertStatus(422);
        $this->assertSame('PENDING', strtoupper($user->fresh()->kyc_status));

        $this->actingAs($admin)->postJson("/admin/kyc/{$new->id}/approve")->assertOk();
        $this->assertSame('VERIFIED', $user->fresh()->kyc_status);
    }

    public function test_csv_export_requires_manage_neutralizes_formulas_and_is_logged() : void
    {
        $user = User::factory()->create(['first_name' => '=HYPERLINK("x")']);
        $this->submit($user);

        $this->actingAs($this->admin('kyc.view'))->get('/admin/kyc/export')->assertStatus(403);

        $res = $this->actingAs($this->admin('kyc.manage'))->get('/admin/kyc/export')->assertOk();
        $csv = $res->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertSame(1, DB::table('kyc_access_logs')->where('action', 'export')->count());
    }

    public function test_daily_submission_cap() : void
    {
        config(['kyc.max_submissions_per_day' => 2]);
        $user = User::factory()->create();
        $this->submit($user);
        $this->submit($user);

        $this->expectException(DomainException::class);
        $this->submit($user);
    }

    public function test_document_number_is_encrypted_and_hashed_and_shared_documents_are_flagged() : void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $docA = $this->submit($a, 'V-123.456');
        $docB = $this->submit($b, 'v123456');

        $raw = DB::table('kyc_documents')->where('id', $docA->id)->value('document_number');
        $this->assertNotSame('V-123.456', $raw);
        $this->assertSame('V-123.456', $docA->fresh()->document_number);
        $this->assertSame($docA->fresh()->document_number_hash, $docB->fresh()->document_number_hash);

        $list = $this->actingAs($this->admin('kyc.view'))->getJson('/admin/kyc/fetch-list')->assertOk();
        $this->assertTrue(collect($list->json('data.rows'))->every(fn ($r) => $r['shared_document'] === true));

        $show = $this->actingAs($this->admin('kyc.view'))->getJson("/admin/kyc/{$docA->id}/show")->assertOk();
        $this->assertSame($b->username, $show->json('data.shared_document_accounts.0.username'));
    }

    public function test_image_is_not_cached_and_access_is_logged() : void
    {
        $user = User::factory()->create();
        $doc = $this->submit($user);
        $admin = $this->admin('kyc.view');

        $res = $this->actingAs($admin)->get("/admin/kyc/{$doc->id}/image/front")->assertOk();
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));

        $log = $this->actingAs($admin)->getJson("/admin/kyc/{$doc->id}/access-log")->assertOk();
        $this->assertSame('front', $log->json('data.0.action'));
        $this->assertSame($admin->username, $log->json('data.0.username'));
    }

    public function test_legacy_user_routes_for_approving_are_gone() : void
    {
        $doc = $this->submit(User::factory()->create());

        $this->actingAs($this->admin('kyc.manage'))->postJson("/kyc/{$doc->id}/approve")->assertStatus(404);
    }

    public function test_prune_deletes_old_rejected_files_orphans_and_keeps_approved() : void
    {
        config(['kyc.retention.rejected_days' => 30, 'kyc.retention.approved_days' => null]);
        $user = User::factory()->create(['kyc_status' => 'NONE']);
        $rejected = $this->submit($user);
        $rejected->update(['status' => KycDocument::STATUS_REJECTED, 'reviewed_at' => now()->subDays(40)]);
        $approvedUser = User::factory()->create();
        $approved = $this->submit($approvedUser);
        $approved->update(['status' => KycDocument::STATUS_APPROVED, 'reviewed_at' => now()->subDays(900)]);

        $dir = storage_path('app/private/kyc/kt-orphan');
        @mkdir($dir, 0750, true);
        file_put_contents("{$dir}/x.png", 'x');
        touch("{$dir}/x.png", now()->subDays(3)->getTimestamp());

        $this->artisan('kyc:prune')->assertSuccessful();

        $this->assertFileDoesNotExist(storage_path("app/private/kyc/{$user->id}/" . basename($rejected->front_path)));
        $this->assertNotNull($rejected->fresh()->files_purged_at);
        $this->assertFileExists(storage_path("app/private/{$approved->front_path}"));
        $this->assertFileDoesNotExist("{$dir}/x.png");

        // limpieza de los archivos de este test
        app(KycService::class)->deleteFiles([$approved->front_path]);
        @rmdir(storage_path("app/private/kyc/{$user->id}"));
        @rmdir(storage_path("app/private/kyc/{$approvedUser->id}"));
    }

    public function test_resubmitting_supersedes_previous_pending_and_deletes_its_files() : void
    {
        $user = User::factory()->create();
        $first = $this->submit($user);
        $path = storage_path("app/private/{$first->front_path}");
        $this->assertFileExists($path);

        $second = $this->submit($user);

        $this->assertSame(KycDocument::STATUS_SUPERSEDED, $first->fresh()->status);
        $this->assertFileDoesNotExist($path);
        $this->assertSame(KycDocument::STATUS_PENDING, $second->fresh()->status);
        $this->assertFileExists(storage_path("app/private/{$second->front_path}"));
    }

    public function test_reviewer_cannot_review_own_document() : void
    {
        $admin = $this->admin('kyc.manage');
        $doc = $this->submit($admin);

        $this->actingAs($admin)->postJson("/admin/kyc/{$doc->id}/approve")->assertStatus(422);
        $this->assertSame(KycDocument::STATUS_PENDING, $doc->fresh()->status);
    }

    public function test_stats_single_pass_ignores_superseded_and_is_invalidated() : void
    {
        $user = User::factory()->create();
        $first = $this->submit($user);
        $second = $this->submit($user);
        $admin = $this->admin('kyc.manage');

        $stats = $this->actingAs($admin)->getJson('/admin/kyc/fetch-list')->json('stats');
        $this->assertSame(1, $stats['pending']);
        $this->assertEquals(0.0, $stats['rejection_rate']);

        $this->actingAs($admin)->postJson("/admin/kyc/{$second->id}/reject", ['reason' => 'borroso', 'reason_code' => 'blurry'])->assertOk();
        $stats = $this->actingAs($admin)->getJson('/admin/kyc/fetch-list')->json('stats');
        $this->assertSame(0, $stats['pending']);
        $this->assertSame(1, $stats['rejected_today']);
        $this->assertEquals(100.0, $stats['rejection_rate']);
    }

    public function test_stored_extension_comes_from_content_not_client_name() : void
    {
        $user = User::factory()->create();
        $doc = app(KycService::class)->submitDocument($user, 'dni', '1', $this->file('rarisimo.exe.txt'));

        $this->assertStringEndsWith('.png', $doc->front_path);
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

    private function file(string $name = 'doc.png') : UploadedFile
    {
        $tmp = tempnam(sys_get_temp_dir(), 'kyc');
        file_put_contents($tmp, base64_decode(self::PNG));

        return new UploadedFile($tmp, $name, 'image/png', null, true);
    }

    private function submit(User $user, string $number = 'V-123.456') : KycDocument
    {
        return app(KycService::class)->submitDocument($user, 'dni', $number, $this->file());
    }
}
