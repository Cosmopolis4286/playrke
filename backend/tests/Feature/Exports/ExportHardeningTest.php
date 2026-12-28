<?php

declare(strict_types=1);

namespace Tests\Feature\Exports;

use App\Console\Commands\ExportsPruneCommand;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletMovement;
use App\Jobs\GenerateWalletMovementsExportJob;
use App\Models\Currency;
use App\Models\ExportLog;
use App\Models\Notification;
use App\Models\Role;
use App\Models\User;
use App\Support\Exports\CsvExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class ExportHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp() : void
    {
        parent::setUp();

        Storage::fake('local');
        $role = new Role(['name' => 'admin', 'guard_name' => 'web', 'prefix' => 'ADMIN', 'type' => 'web']);
        $role->id = Role::generateSnowflakeId();
        $role->save();

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        foreach (['users.view', 'users.export', 'wallet.movements.view', 'wallet.movements.export', 'audit.view'] as $p) {
            $this->admin->givePermissionTo($p);
        }
        RateLimiter::clear('export:' . $this->admin->id . ':m');
        RateLimiter::clear('export:' . $this->admin->id . ':h');
    }

    private function movements(int $n) : void
    {
        $player = User::factory()->create();
        $currency = Currency::firstOrCreate(['iso_code' => 'USD'], ['name' => 'Dollar', 'type' => 'FIAT']);
        $wallet = Wallet::create(['user_id' => $player->id, 'currency_id' => $currency->id, 'balance' => 100.0, 'bonus_balance' => 0, 'status' => 'ACTIVE']);
        for ($i = 0; $i < $n; $i++) {
            WalletMovement::create(['wallet_id' => $wallet->id, 'user_id' => $player->id, 'type' => WalletMovement::TYPE_DEPOSIT, 'status' => WalletMovement::STATUS_PENDING, 'amount' => 10 + $i, 'balance_before' => 100.0, 'balance_after' => 100.0]);
        }
    }

    // ── A: frecuencia, registro, permisos y consultas ─────────────────────

    public function test_an_export_is_logged_with_filter_names_but_never_their_values() : void
    {
        User::factory()->count(3)->create();

        $res = $this->actingAs($this->admin)->get('/admin/user/export?search=persona-secreta&status=active')->assertOk();
        $res->streamedContent();

        $log = ExportLog::where('type', 'usuarios')->firstOrFail();
        $this->assertEquals($this->admin->id, $log->user_id);
        $this->assertSame(ExportLog::STATUS_COMPLETED, $log->status);
        $this->assertEqualsCanonicalizing(['search', 'status'], $log->filter_keys);
        $this->assertStringNotContainsString('persona-secreta', json_encode($log->toArray()));
    }

    public function test_exports_need_their_own_export_permission_not_just_the_view_one() : void
    {
        $viewer = User::factory()->create();
        $viewer->givePermissionTo('users.view');

        $this->actingAs($viewer)->get('/admin/user/export')->assertStatus(302);
        $this->assertSame(0, ExportLog::count());
    }

    public function test_exports_are_rate_limited_per_user() : void
    {
        config(['exports.per_minute' => 2]);

        $this->actingAs($this->admin)->get('/admin/user/export')->assertOk()->streamedContent();
        $this->actingAs($this->admin)->get('/admin/user/export')->assertOk()->streamedContent();
        $this->actingAs($this->admin)->get('/admin/user/export')->assertStatus(429);

        $this->assertSame(2, ExportLog::count());
        $this->assertSame(1, (int) Cache::get(CsvExport::THROTTLED_COUNTER . now()->format('Y-m-d')));
    }

    public function test_the_csv_has_a_utf8_bom_and_safe_headers() : void
    {
        $res = $this->actingAs($this->admin)->get('/admin/user/export')->assertOk();
        $body = $res->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $this->assertStringContainsString('charset=UTF-8', (string) $res->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
    }

    public function test_the_row_cap_cuts_the_file_with_a_note_and_logs_it() : void
    {
        User::factory()->count(5)->create();
        config(['exports.max_rows' => 2]);

        $body = $this->actingAs($this->admin)->get('/admin/user/export')->assertOk()->streamedContent();

        $this->assertStringContainsString('# Exportación cortada en 2 filas', $body);
        $log = ExportLog::where('type', 'usuarios')->firstOrFail();
        $this->assertSame(ExportLog::STATUS_TRUNCATED, $log->status);
        $this->assertSame(2, $log->row_count);
    }

    public function test_the_users_export_does_not_run_a_query_per_row() : void
    {
        User::factory()->count(30)->create();

        $queries = 0;
        DB::listen(function() use (&$queries) {
            $queries++;
        });
        $this->actingAs($this->admin)->get('/admin/user/export')->assertOk()->streamedContent();

        // Con N+1 serían ~3 consultas por fila (>90); con eager loading y bloques de 500 son unas pocas.
        $this->assertLessThan(40, $queries);
    }

    // ── B: entrega diferida ───────────────────────────────────────────────

    public function test_a_big_wallet_export_is_queued_and_the_user_is_told() : void
    {
        Queue::fake();
        $this->movements(3);
        config(['exports.sync_max_rows' => 2]);

        $this->actingAs($this->admin)->getJson('/wallet-movements/export?status=pending')->assertStatus(202)->assertJsonPath('queued', true);

        Queue::assertPushed(GenerateWalletMovementsExportJob::class);
        $log = ExportLog::firstOrFail();
        $this->assertSame(ExportLog::STATUS_QUEUED, $log->status);
        $this->assertSame(['status' => 'pending'], $log->payload);
        $this->assertTrue(Notification::where('user_id', $this->admin->id)->where('title', 'Exportación en cola')->exists());
    }

    public function test_the_queued_export_writes_the_file_and_only_the_owner_can_download_it() : void
    {
        $this->movements(3);
        config(['exports.sync_max_rows' => 2]);
        Queue::fake();
        $this->actingAs($this->admin)->getJson('/wallet-movements/export')->assertStatus(202);
        $log = ExportLog::firstOrFail();

        (new GenerateWalletMovementsExportJob($log->id))->handle(app(\App\Domains\Wallet\Contracts\WalletMovementRepositoryInterface::class));

        $log->refresh();
        $this->assertSame(ExportLog::STATUS_COMPLETED, $log->status);
        $this->assertSame(3, $log->row_count);
        $this->assertNull($log->payload);
        Storage::disk('local')->assertExists($log->file_path);
        $this->assertStringStartsWith("\xEF\xBB\xBF", Storage::disk('local')->get($log->file_path));

        $ready = Notification::where('user_id', $this->admin->id)->where('title', 'Exportación lista')->firstOrFail();
        $url = $ready->data['url'];
        $this->assertStringStartsWith('/exports/', $url);

        $this->actingAs($this->admin)->get($url)->assertOk();
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->actingAs($this->admin)->get('/exports/' . $log->id . '/download')->assertStatus(403); // sin firma
    }

    public function test_an_expired_export_link_returns_410() : void
    {
        $log = ExportLog::create(['user_id' => $this->admin->id, 'type' => 'x', 'status' => 'completed', 'file_path' => 'exports/a.csv', 'expires_at' => now()->subMinute()]);
        Storage::disk('local')->put('exports/a.csv', 'x');
        $url = URL::temporarySignedRoute('exports.download', now()->addMinutes(5), ['exportLog' => $log->id], absolute: false);

        $this->actingAs($this->admin)->get($url)->assertStatus(410);
    }

    public function test_prune_removes_expired_files_and_closes_stuck_exports() : void
    {
        Storage::disk('local')->put('exports/old.csv', 'x');
        $expired = ExportLog::create(['user_id' => $this->admin->id, 'type' => 'x', 'status' => 'completed', 'file_path' => 'exports/old.csv', 'expires_at' => now()->subHour()]);
        $stuck = ExportLog::create(['user_id' => $this->admin->id, 'type' => 'x', 'status' => 'running', 'payload' => ['a' => 1]]);
        DB::table('export_logs')->where('id', $stuck->id)->update(['created_at' => now()->subDays(2)]);
        $ancient = ExportLog::create(['user_id' => $this->admin->id, 'type' => 'x', 'status' => 'completed']);
        DB::table('export_logs')->where('id', $ancient->id)->update(['created_at' => now()->subDays(400)]);

        $this->artisan('exports:prune')->assertSuccessful();

        Storage::disk('local')->assertMissing('exports/old.csv');
        $this->assertNull($expired->refresh()->file_path);
        $this->assertSame(ExportLog::STATUS_FAILED, $stuck->refresh()->status);
        $this->assertNull($stuck->payload);
        $this->assertNull(ExportLog::find($ancient->id));
        $this->assertTrue(class_exists(ExportsPruneCommand::class));
    }

    // ── C: métricas ───────────────────────────────────────────────────────

    public function test_the_exports_overview_shows_who_exported_without_personal_data() : void
    {
        $this->actingAs($this->admin)->get('/admin/user/export')->assertOk()->streamedContent();
        Cache::flush();

        $res = $this->actingAs($this->admin)->getJson('/admin/exports/overview')->assertOk();

        $this->assertSame('usuarios', $res->json('by_type.0.type'));
        $this->assertSame($this->admin->username, $res->json('recent.0.username'));
        $this->assertStringNotContainsString($this->admin->email, $res->getContent());

        $noAudit = User::factory()->create();
        $noAudit->givePermissionTo('users.view');
        $this->actingAs($noAudit)->getJson('/admin/exports/overview')->assertForbidden();
    }

    public function test_every_export_goes_through_the_central_helper() : void
    {
        $offenders = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path('Http'))) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php' && str_contains(file_get_contents($file->getPathname()), 'streamDownload')) {
                $offenders[] = $file->getPathname();
            }
        }

        $this->assertSame([], $offenders, 'Usa App\Support\Exports\CsvExport::download() en vez de streamDownload().');
    }

    public function test_the_migration_keeps_the_export_for_everyone_who_could_already_see_the_data() : void
    {
        $role = new Role(['name' => 'staff_x', 'guard_name' => 'web', 'prefix' => 'STAFFX', 'type' => 'web']);
        $role->id = Role::generateSnowflakeId();
        $role->save();
        $role->permissions()->attach(\Spatie\Permission\Models\Permission::where('name', 'users.view')->firstOrFail()->id);
        $direct = User::factory()->create();
        $direct->givePermissionTo('commerces.view');
        $none = User::factory()->create();
        \Spatie\Permission\Models\Permission::where('name', 'users.export')->delete();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        (require database_path('migrations/2027_01_17_000001_create_export_logs_and_export_permissions.php'))->up();

        $this->assertTrue($role->fresh()->hasPermissionTo('users.export'));
        $this->assertTrue($direct->permissions()->where('name', 'commerces.export')->exists());
        $this->assertFalse($none->permissions()->where('name', 'users.export')->exists());
    }
}
