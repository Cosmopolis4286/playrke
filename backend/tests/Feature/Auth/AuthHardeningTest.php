<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Models\UserSecurityEvent;
use App\Notifications\QueuedResetPassword as ResetPassword;
use App\Services\TosService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class AuthHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp() : void
    {
        parent::setUp();
        // Estos tests usan la tabla sessions (driver database, como en local); el modo Redis se prueba aparte.
        config(['session.driver' => 'database']);
    }

    public function test_a_password_reset_closes_every_session_of_the_user() : void
    {
        Notification::fake();
        $user = User::factory()->create();
        $this->seedSession($user, 'stolen-session');

        $this->post('/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function($notification) use ($user) {
            $this->post('/resetPassword', [
                'token' => $notification->token, 'email' => $user->email,
                'password' => 'brand-new-pass1', 'password_confirmation' => 'brand-new-pass1',
            ])->assertOk();

            return true;
        });

        $this->assertDatabaseMissing('sessions', ['id' => 'stolen-session']);
    }

    public function test_a_successful_login_clears_the_account_counter() : void
    {
        config(['auth.account_max_failures' => 3]);
        RateLimiter::clear('login-account|ok@example.com');
        User::factory()->create(['email' => 'ok@example.com', 'username' => 'okuser']);

        $this->postJson('/login', ['login' => 'ok@example.com', 'password' => 'mala'])->assertStatus(422);
        $this->postJson('/login', ['login' => 'ok@example.com', 'password' => 'password'])->assertOk();

        $this->assertSame(0, RateLimiter::attempts('login-account|ok@example.com'));
    }

    public function test_a_weak_password_is_rejected_everywhere() : void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->patchJson('/profile/password', [
            'current_password' => 'password', 'new_password' => 'abcdefgh', 'new_password_confirmation' => 'abcdefgh',
        ])->assertStatus(422)->assertJsonValidationErrors(['new_password']);

        $this->actingAs($user)->put('/password', [
            'current_password' => 'password', 'password' => '12345678', 'password_confirmation' => '12345678',
        ])->assertSessionHasErrorsIn('updatePassword', 'password');
    }

    public function test_changing_the_password_closes_the_other_sessions_and_keeps_the_current_one() : void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->seedSession($user, 'old-device-1');
        $this->seedSession($user, 'old-device-2');
        $this->seedSession($other, 'someone-else');

        $this->actingAs($user)->patchJson('/profile/password', [
            'current_password' => 'password', 'new_password' => 'brand-new-pass1', 'new_password_confirmation' => 'brand-new-pass1',
        ])->assertOk();

        $this->assertDatabaseMissing('sessions', ['id' => 'old-device-1']);
        $this->assertDatabaseMissing('sessions', ['id' => 'old-device-2']);
        $this->assertDatabaseHas('sessions', ['id' => 'someone-else']);
    }

    public function test_failures_against_one_account_lock_it_even_when_the_attacker_rotates_ips() : void
    {
        config(['auth.account_max_failures' => 3]);
        RateLimiter::clear('login-account|victima@example.com');
        User::factory()->create(['email' => 'victima@example.com', 'username' => 'victima']);

        foreach (['10.0.0.1', '10.0.0.2', '10.0.0.3'] as $ip) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson('/login', ['login' => 'victima@example.com', 'password' => 'mala'])
                ->assertStatus(422);
        }

        // Una IP nueva, y ni con la contraseña correcta entra: la cuenta está bloqueada temporalmente.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.4'])
            ->postJson('/login', ['login' => 'victima@example.com', 'password' => 'password'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['login']);
        $this->assertGuest();
    }

    public function test_sessions_prune_deletes_only_expired_sessions_in_batches() : void
    {
        config(['session.driver' => 'database', 'session.lifetime' => 120]);
        $user = User::factory()->create();
        DB::table('sessions')->insert([
            ['id' => 'fresh', 'user_id' => $user->id, 'payload' => 'p', 'last_activity' => time()],
            ['id' => 'old-1', 'user_id' => $user->id, 'payload' => 'p', 'last_activity' => time() - 3 * 3600],
            ['id' => 'old-2', 'user_id' => null, 'payload' => 'p', 'last_activity' => time() - 9 * 3600],
        ]);

        $this->artisan('sessions:prune')->expectsOutputToContain('Se purgaron 2 sesiones')->assertSuccessful();

        $this->assertDatabaseHas('sessions', ['id' => 'fresh']);
        $this->assertDatabaseMissing('sessions', ['id' => 'old-1']);
        $this->assertDatabaseMissing('sessions', ['id' => 'old-2']);
    }

    public function test_the_active_sessions_counter_works_with_both_drivers() : void
    {
        $counter = app(\App\Services\Security\ActiveSessionsCounter::class);
        $user = User::factory()->create();

        // database: cuenta la tabla sessions por last_activity.
        config(['session.driver' => 'database']);
        DB::table('sessions')->insert([
            ['id' => 'a', 'user_id' => $user->id, 'payload' => 'p', 'last_activity' => time() - 60],
            ['id' => 'b', 'user_id' => $user->id, 'payload' => 'p', 'last_activity' => time() - 3600],
        ]);
        $this->assertSame(1, $counter->count(15));

        // Redis/array: latidos de TrackUserSession.
        config(['session.driver' => 'array']);
        Cache::flush();
        $counter->touch('s1');
        $counter->touch('s2');
        $this->assertSame(2, $counter->count(15));
        $this->travel(20)->minutes();
        $counter->touch('s2');
        $this->assertSame(1, $counter->count(15));
    }

    public function test_the_classic_password_update_closes_sessions_and_records_the_event() : void
    {
        $user = User::factory()->create();
        $this->seedSession($user, 'old-device-1');

        $this->actingAs($user)->put('/password', [
            'current_password' => 'password', 'password' => 'brand-new-pass1', 'password_confirmation' => 'brand-new-pass1',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('sessions', ['id' => 'old-device-1']);
        $this->assertTrue(UserSecurityEvent::where('user_id', $user->id)->where('event', UserSecurityEvent::PASSWORD_CHANGED)->exists());
    }

    public function test_the_middleware_pings_once_a_minute_per_session() : void
    {
        config(['session.driver' => 'array']);
        Cache::flush();
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/profile/two-factor')->assertOk();
        $this->assertSame(1, app(\App\Services\Security\ActiveSessionsCounter::class)->count(15));
    }

    public function test_the_tos_version_is_cached_across_calls() : void
    {
        \App\Models\TosVersion::create(['version' => '7.7', 'title' => 'T', 'content_key' => 'k', 'status' => 'ACTIVE', 'effective_at' => now()->subDay()]);
        $svc = app(TosService::class);
        $svc->invalidateCache();
        $this->assertSame('7.7', $svc->currentVersionString());

        DB::enableQueryLog();
        $this->assertSame('7.7', $svc->currentVersionString());
        $this->assertCount(0, DB::getQueryLog());

        \App\Models\TosVersion::query()->update(['status' => 'INACTIVE']);
        $svc->invalidateCache();
        $this->assertNull($svc->currentVersionString());
    }

    public function test_user_search_matches_by_prefix_and_escapes_wildcards() : void
    {
        \App\Models\Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web'], ['prefix' => 'admin']);
        $me = User::factory()->create(['username' => 'zz_me']);
        $me->assignRole('admin');
        User::factory()->create(['username' => 'maria_lopez', 'first_name' => 'Maria', 'last_name' => 'Lopez', 'email' => 'm@x.com']);
        User::factory()->create(['username' => 'otro', 'first_name' => 'Pedro', 'last_name' => 'Amaria', 'email' => 'p@x.com']);

        $search = fn (string $term) => $this->actingAs($me)->getJson('/users/search?search=' . urlencode($term));
        $res = $search('mar')->assertOk();
        $labels = collect($res->json('data'))->pluck('label')->implode('|');
        $this->assertStringContainsString('maria_lopez', $labels);
        // "Amaria" contiene "mar" pero no empieza con él: ya no aparece (búsqueda por prefijo).
        $this->assertStringNotContainsString('otro', $labels);
        // % y _ son texto, no comodines.
        $this->assertSame([], $search('%')->json('data'));
        $this->assertSame([], $search('m_ria')->json('data'));
    }

    public function test_with_the_redis_style_driver_sessions_are_tracked_in_a_per_user_index_and_revoked() : void
    {
        config(['session.driver' => 'array']);
        $revoker = app(\App\Services\Security\SessionRevoker::class);
        $handler = app('session')->driver()->getHandler();
        $handler->write('sess-a', 'data-a');
        $handler->write('sess-b', 'data-b');
        $handler->write('sess-other', 'data-o');

        $revoker->track(42, 'sess-a', '10.0.0.1', 'Mozilla/5.0 (Windows)');
        $revoker->track(42, 'sess-b', '10.0.0.2', 'Mozilla/5.0 (Android)');
        $revoker->track(99, 'sess-other', '10.0.0.3', 'x');

        $listed = collect($revoker->sessionsFor(42))->pluck('id')->sort()->values()->all();
        $this->assertSame(['sess-a', 'sess-b'], $listed);

        // Cierra todas menos la actual: la otra sesión del usuario muere, la de un tercero sigue.
        $this->assertSame(1, $revoker->revoke(42, 'sess-a'));
        $this->assertSame('', $handler->read('sess-b'));
        $this->assertSame('data-a', $handler->read('sess-a'));
        $this->assertSame('data-o', $handler->read('sess-other'));

        // revokeOne solo cierra sesiones del propio usuario.
        $this->assertFalse($revoker->revokeOne(42, 'sess-other'));
        $this->assertTrue($revoker->revokeOne(42, 'sess-a'));
        $this->assertSame('', $handler->read('sess-a'));
        $this->assertSame([], $revoker->sessionsFor(42));
    }

    private function seedSession(User $user, string $id) : void
    {
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $user->id, 'ip_address' => '10.0.0.1', 'user_agent' => 'x',
            'payload' => 'p', 'last_activity' => time(),
        ]);
    }
}
