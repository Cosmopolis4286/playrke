<?php

declare(strict_types=1);

namespace Tests\Feature\Delivery;

use App\Domains\Wallet\Services\WalletMovementsReportService;
use App\Jobs\SendWebPushNotificationJob;
use App\Mail\ErrorAlertMail;
use App\Mail\SpecificPermissionExpiredMail;
use App\Mail\SpecificPermissionExpiringMail;
use App\Mail\WalletMovementsSummaryMail;
use App\Models\DeliveryLog;
use App\Models\Notification;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\UserSpecificPermissionGrant;
use App\Notifications\QueuedResetPassword;
use App\Notifications\QueuedVerifyEmail;
use App\Services\NotificationService;
use App\Services\Push\WebPushGateway;
use App\Services\Roles\Admin\User\SpecificPermissionExpiryService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DeliveryHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const FCM = 'https://fcm.googleapis.com/fcm/send/abc123';

    private function admin() : User
    {
        $a = User::factory()->create();
        Permission::firstOrCreate(['name' => 'users.view', 'guard_name' => 'web']);
        $a->givePermissionTo('users.view');

        return $a;
    }

    private function fakeGateway(array $results = [], bool $configured = true) : object
    {
        $fake = new class($results, $configured) implements WebPushGateway {
            public array $payloads = [];

            public function __construct(public array $results, public bool $configured)
            {
            }

            public function configured() : bool
            {
                return $this->configured;
            }

            public function send(Collection $subscriptions, array $payload) : array
            {
                $this->payloads[] = $payload;

                return $this->results;
            }
        };
        $this->app->instance(WebPushGateway::class, $fake);
        config(['webpush.public_key' => 'BPUBLIC', 'webpush.private_key' => 'PRIVATE']);

        return $fake;
    }

    private function subscribe(User $user, string $endpoint = self::FCM) : PushSubscription
    {
        return PushSubscription::create([
            'user_id' => $user->id, 'endpoint_hash' => PushSubscription::hashEndpoint($endpoint), 'endpoint' => $endpoint,
            'p256dh' => 'key-p256dh', 'auth' => 'key-auth',
        ]);
    }

    // ── A: correo ─────────────────────────────────────────────────────────

    public function test_password_reset_and_verification_mails_go_through_the_queue() : void
    {
        $this->assertInstanceOf(ShouldQueue::class, new QueuedResetPassword('t'));
        $this->assertInstanceOf(ShouldQueue::class, new QueuedVerifyEmail);
        Queue::fake();
        $user = User::factory()->create(['email_verified_at' => null]);

        $this->postJson('/forgot-password', ['email' => $user->email])->assertOk();
        $this->actingAs($user)->post('/email/verification-notification');

        Queue::assertPushed(SendQueuedNotifications::class, 2);
    }

    public function test_forgot_password_gives_the_same_answer_for_unknown_and_existing_emails() : void
    {
        NotificationFacade::fake();
        $user = User::factory()->create();

        $known = $this->postJson('/forgot-password', ['email' => $user->email]);
        $unknown = $this->postJson('/forgot-password', ['email' => 'nadie@example.org']);

        $this->assertSame($known->status(), $unknown->status());
        $this->assertSame($known->json('message'), $unknown->json('message'));
        NotificationFacade::assertSentTo($user, QueuedResetPassword::class);
    }

    public function test_mailables_retry_and_carry_their_type() : void
    {
        $user = User::factory()->create();
        $grant = new UserSpecificPermissionGrant(['permission_name' => 'x']);
        foreach ([new ErrorAlertMail('x'), new SpecificPermissionExpiredMail($user, $grant), new SpecificPermissionExpiringMail($user, $grant), new WalletMovementsSummaryMail([], 'reports/x.csv')] as $mail) {
            $this->assertSame(3, $mail->tries);
            $this->assertSame([60, 300], $mail->backoff);
            $this->assertNotEmpty($mail->headers()->text['X-PlayRKE-Type']);
        }
    }

    public function test_the_weekly_summary_writes_one_csv_with_usernames_and_queues_a_small_payload() : void
    {
        Storage::fake('local');
        Mail::fake();
        $admin = User::factory()->create(['status' => 'ACTIVE']);
        Permission::firstOrCreate(['name' => 'wallet.movements.manage', 'guard_name' => 'web']);
        $admin->givePermissionTo('wallet.movements.manage');
        $second = User::factory()->create(['status' => 'ACTIVE']);
        $second->givePermissionTo('wallet.movements.manage');

        $sent = app(WalletMovementsReportService::class)->sendWeeklySummary();

        $this->assertSame(2, $sent);
        Mail::assertQueued(WalletMovementsSummaryMail::class, 2);
        $files = Storage::disk('local')->files('reports');
        $this->assertCount(1, $files, 'un solo CSV para todos los destinatarios');
        $header = Storage::disk('local')->get($files[0]);
        $this->assertStringContainsString('Usuario', $header);
        $this->assertStringNotContainsString('Email', $header);
        $mail = new WalletMovementsSummaryMail(['x' => 1], $files[0]);
        $this->assertLessThan(5000, strlen(serialize(new SendQueuedMailable($mail))));
    }

    public function test_the_alert_mail_is_queued() : void
    {
        Mail::fake();
        Mail::to('soporte@example.org')->queue(new ErrorAlertMail('x'));

        Mail::assertQueued(ErrorAlertMail::class);
    }

    // ── B: registro, preferencia y mantenimiento ───────────────────────────

    public function test_sent_mails_are_logged_by_type_and_domain_without_the_address() : void
    {
        Mail::to('persona@gmail.com')->send(new ErrorAlertMail('x'));

        $log = DeliveryLog::first();
        $this->assertSame(['mail', 'error_alert', 'sent', 'gmail.com'], [$log->channel, $log->type, $log->status, $log->recipient_domain]);
        $this->assertStringNotContainsString('persona', json_encode($log->toArray()));
    }

    public function test_a_mail_that_runs_out_of_retries_is_logged_as_failed() : void
    {
        $job = \Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $job->shouldReceive('resolveName')->andReturn(SendQueuedMailable::class);
        $job->shouldReceive('payload')->andReturn(['data' => ['command' => serialize(new SendQueuedMailable(new ErrorAlertMail('x')))]]);

        event(new JobFailed('database', $job, new \RuntimeException('smtp caído')));

        $log = DeliveryLog::first();
        $this->assertSame(['error_alert', 'failed'], [$log->type, $log->status]);
        $this->assertSame('smtp caído', $log->error);
    }

    public function test_prune_removes_old_logs_failed_jobs_and_reports_but_keeps_recent_ones() : void
    {
        Storage::fake('local');
        config(['delivery.log_days' => 30, 'delivery.failed_jobs_days' => 7, 'delivery.reports_days' => 10]);
        DeliveryLog::record('mail', 'a', 'sent');
        DB::table('delivery_logs')->insert(['channel' => 'mail', 'type' => 'old', 'status' => 'sent', 'created_at' => now()->subDays(40)]);
        foreach ([[now()->subDays(20), 'old'], [now()->subDay(), 'new']] as [$when, $uuid]) {
            DB::table('failed_jobs')->insert(['uuid' => $uuid, 'connection' => 'x', 'queue' => 'x', 'payload' => '{}', 'exception' => 'e', 'failed_at' => $when]);
        }
        Storage::disk('local')->put('reports/old.csv', 'x');
        touch(Storage::disk('local')->path('reports/old.csv'), now()->subDays(20)->getTimestamp());
        Storage::disk('local')->put('reports/new.csv', 'x');

        $this->artisan('delivery:prune')->assertExitCode(0);

        $this->assertSame(['a'], DB::table('delivery_logs')->pluck('type')->all());
        $this->assertSame(['new'], DB::table('failed_jobs')->pluck('uuid')->all());
        $this->assertSame(['reports/new.csv'], Storage::disk('local')->files('reports'));
    }

    public function test_misconfigured_mail_in_production_is_reported() : void
    {
        $this->app['env'] = 'production';
        config(['mail.default' => 'log', 'mail.from.address' => 'hello@example.com']);

        $warnings = \App\Console\Commands\DeliveryPruneCommand::configurationWarnings();

        $this->assertCount(2, $warnings);
        $this->assertStringContainsString('MAIL_MAILER', $warnings[0]);
    }

    public function test_the_user_can_turn_optional_mail_on_and_off() : void
    {
        $user = User::factory()->create(['is_email_notifications_enabled' => true]);

        $this->actingAs($user)->putJson('/email-notifications', ['enabled' => false])->assertOk()->assertJsonPath('enabled', false);
        $this->assertFalse((bool) $user->fresh()->is_email_notifications_enabled);
        $this->actingAs($user)->getJson('/email-notifications')->assertOk()->assertJsonPath('enabled', false);
        $this->putJson('/email-notifications', [])->assertStatus(422);
    }

    public function test_the_expiring_soon_mail_respects_the_preference() : void
    {
        Mail::fake();
        \App\Models\Role::firstOrCreate(['name' => 'superadmin', 'guard_name' => 'web'], ['prefix' => 'superadmin']);
        [$on, $off] = [User::factory()->create(['is_email_notifications_enabled' => true]), User::factory()->create(['is_email_notifications_enabled' => false])];
        foreach ([$on, $off] as $u) {
            UserSpecificPermissionGrant::create(['user_id' => $u->id, 'permission_name' => 'users.view', 'granted_by' => $u->id, 'expires_at' => now()->addDay()]);
        }

        app(SpecificPermissionExpiryService::class)->notifyExpiringSoon(3);

        Mail::assertQueued(SpecificPermissionExpiringMail::class, 1);
        Mail::assertQueued(SpecificPermissionExpiringMail::class, fn ($m) => $m->user->is($on));
    }

    public function test_the_admin_delivery_overview_has_only_counts() : void
    {
        DeliveryLog::record('mail', 'wallet_summary', 'sent', 'gmail.com');
        DeliveryLog::record('mail', 'wallet_summary', 'failed', null, 'x');
        DeliveryLog::record('push', 'TRIVIA_STARTING_SOON', 'sent');
        $this->fakeGateway();
        $u = User::factory()->create();
        $this->subscribe($u);

        $res = $this->actingAs($this->admin())->getJson('/admin/delivery/overview')->assertOk();

        $res->assertJsonPath('push.subscriptions', 1)->assertJsonPath('push.configured', true)->assertJsonPath('queue.failed_jobs', 0);
        $mail = collect($res->json('by_type'))->firstWhere('type', 'wallet_summary');
        $this->assertEquals([1, 1, 50], [$mail['sent'], $mail['failed'], $mail['delivery_pct']]);
        $this->assertStringNotContainsString($u->email, $res->getContent());
    }

    // ── C: Web Push ───────────────────────────────────────────────────────

    public function test_a_browser_can_subscribe_and_the_keys_are_stored_encrypted() : void
    {
        $this->fakeGateway();
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/push', ['endpoint' => self::FCM, 'keys' => ['p256dh' => 'PLAIN-P256', 'auth' => 'PLAIN-AUTH']])
            ->assertOk()->assertJsonPath('devices', 1)->assertJsonPath('public_key', 'BPUBLIC');

        $raw = DB::table('push_subscriptions')->first();
        $this->assertStringNotContainsString('PLAIN-P256', $raw->p256dh);
        $this->assertSame('PLAIN-AUTH', PushSubscription::first()->auth);
    }

    public function test_only_known_push_services_are_accepted_so_the_server_cannot_be_used_as_a_proxy() : void
    {
        $this->fakeGateway();
        $user = User::factory()->create();

        foreach (['http://fcm.googleapis.com/x', 'https://127.0.0.1/x', 'https://evil.example.com/x', 'https://fcm.googleapis.com.evil.com/x', 'https://fcm.googleapis.com:8443/x', 'https://user@fcm.googleapis.com/x'] as $endpoint) {
            $this->actingAs($user)->postJson('/push', ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'a', 'auth' => 'b']])->assertStatus(422);
        }
        $this->assertSame(0, PushSubscription::count());
        $this->actingAs($user)->postJson('/push', ['endpoint' => 'https://updates.push.services.mozilla.com/wpush/v2/abc', 'keys' => ['p256dh' => 'a', 'auth' => 'b']])->assertOk();
    }

    public function test_push_is_unavailable_without_keys() : void
    {
        $this->app->instance(WebPushGateway::class, new class implements WebPushGateway {
            public function configured() : bool
            {
                return false;
            }

            public function send(Collection $subscriptions, array $payload) : array
            {
                return [];
            }
        });
        $user = User::factory()->create();
        $this->actingAs($user)->postJson('/push', ['endpoint' => self::FCM, 'keys' => ['p256dh' => 'a', 'auth' => 'b']])->assertStatus(503);
        $this->actingAs($user)->getJson('/push')->assertOk()->assertJsonPath('available', false)->assertJsonPath('public_key', null);
    }

    public function test_devices_per_user_are_capped() : void
    {
        $this->fakeGateway();
        $user = User::factory()->create();
        config(['webpush.max_devices_per_user' => 2]);
        foreach (['a', 'b', 'c'] as $i => $n) {
            $this->actingAs($user)->postJson('/push', ['endpoint' => "https://fcm.googleapis.com/fcm/send/{$n}", 'keys' => ['p256dh' => 'a', 'auth' => 'b']])->assertOk();
        }
        $this->assertSame(2, PushSubscription::where('user_id', $user->id)->count());
    }

    public function test_a_user_removes_only_their_own_subscription() : void
    {
        $this->fakeGateway();
        [$me, $other] = [User::factory()->create(), User::factory()->create()];
        $this->subscribe($me);
        $this->subscribe($other, 'https://fcm.googleapis.com/fcm/send/other');

        $this->actingAs($me)->deleteJson('/push', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/other'])->assertOk();
        $this->assertSame(2, PushSubscription::count());
        $this->actingAs($me)->deleteJson('/push', ['endpoint' => self::FCM])->assertOk();
        $this->assertSame(1, PushSubscription::count());
    }

    public function test_the_job_delivers_cleans_expired_browsers_and_counts_failures() : void
    {
        $user = User::factory()->create();
        $ok = $this->subscribe($user, 'https://fcm.googleapis.com/fcm/send/ok');
        $gone = $this->subscribe($user, 'https://fcm.googleapis.com/fcm/send/gone');
        $flaky = $this->subscribe($user, 'https://fcm.googleapis.com/fcm/send/flaky');
        $gateway = $this->fakeGateway([
            $ok->id => ['ok' => true, 'expired' => false, 'reason' => null],
            $gone->id => ['ok' => false, 'expired' => true, 'reason' => '410'],
            $flaky->id => ['ok' => false, 'expired' => false, 'reason' => '500'],
        ]);
        $n = Notification::create(['user_id' => $user->id, 'type' => 'TRIVIA_STARTING_SOON', 'title' => 'Trivia', 'message' => 'Empieza', 'data' => ['url' => 'https://evil.example.com/robo'], 'is_read' => false]);

        (new SendWebPushNotificationJob((string) $n->id))->handle($gateway);

        $this->assertNotNull($ok->fresh()->last_success_at);
        $this->assertNull(PushSubscription::find($gone->id));
        $this->assertSame(1, $flaky->fresh()->failures);
        $this->assertSame('sent', $n->fresh()->push_status);
        $this->assertSame('/', $gateway->payloads[0]['url'], 'nunca una URL externa');
        $this->assertEquals(['sent' => 1, 'expired' => 1, 'failed' => 1], DeliveryLog::where('channel', 'push')->pluck('status')->countBy()->all());
    }

    public function test_a_subscription_that_keeps_failing_is_dropped() : void
    {
        config(['webpush.max_failures' => 2]);
        $user = User::factory()->create();
        $sub = $this->subscribe($user);
        $sub->update(['failures' => 1]);
        $gateway = $this->fakeGateway([$sub->id => ['ok' => false, 'expired' => false, 'reason' => '500']]);
        $n = Notification::create(['user_id' => $user->id, 'type' => 'TRIVIA_STARTING_SOON', 'title' => 't', 'message' => 'm', 'data' => [], 'is_read' => false]);

        (new SendWebPushNotificationJob((string) $n->id))->handle($gateway);

        $this->assertNull(PushSubscription::find($sub->id));
        $this->assertSame('failed', $n->fresh()->push_status);
    }

    public function test_only_allowed_types_for_subscribed_users_are_forwarded_to_push() : void
    {
        Queue::fake();
        $this->fakeGateway();
        [$subscribed, $plain] = [User::factory()->create(), User::factory()->create()];
        $this->subscribe($subscribed);
        $service = app(NotificationService::class);

        $service->create((string) $subscribed->id, 'TRIVIA_STARTING_SOON', 'Trivia', 'Empieza pronto');
        $service->create((string) $plain->id, 'TRIVIA_STARTING_SOON', 'Trivia', 'Empieza pronto');
        $service->create((string) $subscribed->id, 'WALLET_DEPOSIT', 'Saldo', 'Tu saldo');

        Queue::assertPushed(SendWebPushNotificationJob::class, 1);
    }

    public function test_the_vapid_command_prints_a_key_pair() : void
    {
        $this->artisan('push:vapid')->expectsOutputToContain('VAPID_PUBLIC_KEY=')->expectsOutputToContain('VAPID_PRIVATE_KEY=')->assertExitCode(0);
    }
}
