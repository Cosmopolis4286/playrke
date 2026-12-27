<?php

namespace Tests\Feature\Notifications;

use App\Events\Notifications\NotificationCreated;
use App\Models\Notification;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class NotificationsHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_broadcast_is_queued_and_a_broadcast_failure_never_breaks_creation() : void
    {
        Event::fake([NotificationCreated::class]);
        $u = User::factory()->create();
        $this->notify($u);
        Event::assertDispatched(NotificationCreated::class);

        $event = new NotificationCreated(Notification::first());
        $this->assertSame('notifications', $event->broadcastQueue());
        $this->assertFalse($event->shouldBroadcastNow());
    }

    public function test_center_page_renders_and_foreign_notifications_are_not_touched() : void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $n = $this->notify($b);

        $this->actingAs($a)->get('/notifications/center')->assertOk();
        $this->actingAs($a)->postJson("/notifications/{$n->id}/mark-read")->assertStatus(404);
        $this->actingAs($a)->deleteJson("/notifications/{$n->id}")->assertStatus(404);
        $this->assertFalse($n->fresh()->is_read);
    }

    public function test_creation_survives_broadcast_exception() : void
    {
        Event::listen(NotificationCreated::class, fn () => throw new RuntimeException('reverb caído'));
        $u = User::factory()->create();

        $n = $this->notify($u);

        $this->assertNotNull($n->id);
        $this->assertSame(1, Notification::where('user_id', $u->id)->count());
    }

    public function test_filters_and_limit_are_honored_not_cached_away() : void
    {
        $u = User::factory()->create();
        $this->notify($u, 'SYSTEM');
        $this->notify($u, 'WALLET_UPDATED');
        $this->actingAs($u);

        $this->getJson('/notifications')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/notifications?type=WALLET_UPDATED')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/notifications?limit=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('has_more', true);
        $this->getJson('/notifications?limit=1&page=2')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('has_more', false);

        $this->postJson('/notifications/mark-all-read')->assertOk();
        $this->getJson('/notifications?is_read=0')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/notifications?is_read=1')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_muted_types_are_not_stored_but_critical_ones_cannot_be_muted() : void
    {
        $u = User::factory()->create();
        $this->actingAs($u);

        $this->putJson('/notifications/preferences', ['muted_types' => ['PROMOTION', 'WALLET_UPDATED', 'NOPE']])
            ->assertOk()->assertJsonPath('muted_types', ['PROMOTION']);

        $this->notify($u, 'PROMOTION');
        $this->notify($u, 'WALLET_UPDATED');
        $this->assertSame(['WALLET_UPDATED'], Notification::where('user_id', $u->id)->pluck('type')->all());

        $this->putJson('/notifications/preferences', ['muted_types' => []])->assertOk();
        $this->notify($u, 'PROMOTION');
        $this->assertSame(2, Notification::where('user_id', $u->id)->count());
        $this->getJson('/notifications/preferences')->assertOk()->assertJsonPath('muted_types', []);
    }

    public function test_navbar_composer_loads_notifications_once_per_request() : void
    {
        $u = User::factory()->create();
        $this->notify($u);
        $this->actingAs($u);

        $count = 0;
        DB::listen(function($q) use (&$count) {
            if (str_contains($q->sql, 'from `notifications`') || str_contains($q->sql, 'from "notifications"')) {
                $count++;
            }
        });
        view('includes.notifications')->render();
        view('includes.notifications')->render();
        view('includes.notifications')->render();

        $this->assertLessThanOrEqual(2, $count); // 1 lista + 1 contador, no 3 + 3
    }

    public function test_overview_reports_backlog_and_muted() : void
    {
        $u = User::factory()->create();
        $this->actingAs($u);
        $this->putJson('/notifications/preferences', ['muted_types' => ['PROMOTION']])->assertOk();
        $this->notify($u);
        DB::table('notifications')->update(['created_at' => now()->subDays(40)]);

        $admin = User::factory()->create();
        Permission::firstOrCreate(['name' => 'growth.view', 'guard_name' => 'web']);
        $route = collect(app('router')->getRoutes())->first(fn ($r) => $r->uri() === 'admin/notifications/stats');
        foreach ($route->gatherMiddleware() as $mw) {
            if (str_contains($mw, 'ermission:')) {
                foreach (explode(',', substr($mw, strpos($mw, ':') + 1)) as $p) {
                    Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
                    $admin->givePermissionTo($p);
                }
            }
        }

        $res = $this->actingAs($admin)->getJson('/admin/notifications/stats')->assertOk();
        $this->assertSame(1, $res->json('backlog.unread_total'));
        $this->assertSame(1, $res->json('backlog.unread_older_30d'));
        $this->assertSame('PROMOTION', $res->json('backlog.muted_by_type.0.type'));
    }

    public function test_prune_removes_old_read_and_old_unread_but_keeps_recent() : void
    {
        config(['notifications.prune.read_days' => 90, 'notifications.prune.unread_days' => 180]);
        $u = User::factory()->create();
        $mk = fn (bool $read, int $days) => tap($this->notify($u), fn ($n) => DB::table('notifications')->where('id', $n->id)->update(['is_read' => $read, 'created_at' => now()->subDays($days)]))->id;
        $oldRead = $mk(true, 100);
        $oldUnread = $mk(false, 200);
        $midUnread = $mk(false, 100);
        $recentRead = $mk(true, 10);

        $this->artisan('notifications:prune')->assertSuccessful();

        $left = Notification::where('user_id', $u->id)->pluck('id')->map(fn ($i) => (string) $i)->all();
        $this->assertEqualsCanonicalizing([(string) $midUnread, (string) $recentRead], $left);
        $this->assertNotContains((string) $oldRead, $left);
        $this->assertNotContains((string) $oldUnread, $left);
    }

    private function notify(User $u, string $type = 'SYSTEM', string $title = 't') : Notification
    {
        return app(NotificationService::class)->create((string) $u->id, $type, $title, 'm');
    }
}
