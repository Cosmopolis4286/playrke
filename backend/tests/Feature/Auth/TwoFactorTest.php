<?php

namespace Tests\Feature\Auth;

use App\Models\Role;
use App\Models\User;
use App\Models\UserSecurityEvent;
use App\Services\Security\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private TwoFactorService $twoFactor;

    protected function setUp() : void
    {
        parent::setUp();
        $this->twoFactor = app(TwoFactorService::class);
        config(['session.driver' => 'database']);
        Cache::flush();
    }

    public function test_a_recovery_code_works_once() : void
    {
        $user = User::factory()->create(['email' => 'rec@example.com', 'username' => 'recupera']);
        [, $codes] = $this->enableFor($user);

        $this->postJson('/login', ['login' => 'rec@example.com', 'password' => 'password']);
        $this->postJson('/two-factor-challenge', ['code' => $codes[0]])->assertOk();
        $this->assertCount(7, $user->fresh()->two_factor_recovery_codes);

        auth()->logout();
        $this->flushSession();
        $this->postJson('/login', ['login' => 'rec@example.com', 'password' => 'password']);
        $this->postJson('/two-factor-challenge', ['code' => $codes[0]])->assertStatus(422);
    }

    public function test_a_totp_code_cannot_be_used_twice() : void
    {
        $user = User::factory()->create(['email' => 'rep@example.com', 'username' => 'repetido']);
        [$secret] = $this->enableFor($user);
        $code = $this->twoFactor->codeAt($secret, time());

        $this->postJson('/login', ['login' => 'rep@example.com', 'password' => 'password']);
        $this->postJson('/two-factor-challenge', ['code' => $code])->assertOk();

        auth()->logout();
        $this->flushSession();
        $this->postJson('/login', ['login' => 'rep@example.com', 'password' => 'password']);
        $this->postJson('/two-factor-challenge', ['code' => $code])->assertStatus(422);
    }

    public function test_disabling_needs_password_and_a_valid_code() : void
    {
        $user = User::factory()->create();
        [$secret] = $this->enableFor($user);

        $this->actingAs($user)->deleteJson('/profile/two-factor', ['current_password' => 'password', 'code' => '000000'])->assertStatus(422);
        $this->assertTrue((bool) $user->fresh()->is_two_factor_enabled);

        $this->actingAs($user)->deleteJson('/profile/two-factor', ['current_password' => 'password', 'code' => $this->twoFactor->codeAt($secret, time())])->assertOk();
        $fresh = $user->fresh();
        $this->assertFalse((bool) $fresh->is_two_factor_enabled);
        $this->assertNull($fresh->two_factor_secret);
    }

    public function test_five_wrong_codes_lock_the_challenge_for_that_user() : void
    {
        $user = User::factory()->create(['email' => 'fuerza@example.com', 'username' => 'fuerza']);
        [$secret] = $this->enableFor($user);
        RateLimiter::clear('2fa-attempts|' . $user->id);

        $this->postJson('/login', ['login' => 'fuerza@example.com', 'password' => 'password']);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/two-factor-challenge', ['code' => '000000'])->assertStatus(422);
        }
        // Ni el código correcto sirve ahora: hay que esperar y empezar de nuevo.
        $this->postJson('/two-factor-challenge', ['code' => $this->twoFactor->codeAt($secret, time())])->assertStatus(429);
        $this->assertGuest();
    }

    public function test_login_with_two_factor_needs_the_second_step_and_then_opens_the_session() : void
    {
        $user = User::factory()->create(['email' => 'dos@example.com', 'username' => 'dospasos']);
        [$secret] = $this->enableFor($user);

        $this->postJson('/login', ['login' => 'dos@example.com', 'password' => 'password'])
            ->assertOk()
            ->assertJson(['success' => false, 'two_factor_required' => true]);
        $this->assertGuest();

        // Código inválido: sigue sin sesión.
        $this->postJson('/two-factor-challenge', ['code' => '123456'])->assertStatus(422);
        $this->assertGuest();

        $this->postJson('/two-factor-challenge', ['code' => $this->twoFactor->codeAt($secret, time())])->assertOk()->assertJson(['success' => true]);
        $this->assertAuthenticatedAs($user);
    }

    public function test_required_roles_without_two_factor_are_sent_to_the_profile() : void
    {
        config(['auth.two_factor_required_prefixes' => 'admin']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web'], ['prefix' => 'admin']);
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->actingAs($admin)->getJson('/dashboard')->assertStatus(403)->assertJson(['two_factor_setup_required' => true]);
        // Su perfil sí está disponible para poder activarla.
        $this->actingAs($admin)->getJson('/profile/two-factor')->assertOk()->assertJson(['required' => true]);

        // Con 2FA activa ya no lo frena.
        $this->enableFor($admin);
        $this->actingAs($admin->fresh())->getJson('/profile/two-factor')->assertOk();
        $this->assertNotSame(403, $this->actingAs($admin->fresh())->getJson('/dashboard')->status());
    }

    public function test_setup_confirm_enables_two_factor_and_returns_recovery_codes_once() : void
    {
        $user = User::factory()->create();

        $setup = $this->actingAs($user)->postJson('/profile/two-factor/setup', ['current_password' => 'password'])->assertOk();
        $this->assertStringStartsWith('data:image/png;base64,', $setup->json('qr'));
        $this->assertNotEmpty($setup->json('secret'));
        $this->assertFalse((bool) $user->fresh()->is_two_factor_enabled);

        // Código incorrecto: no activa.
        $this->actingAs($user)->postJson('/profile/two-factor/confirm', ['code' => '000000'])->assertStatus(422);

        $code = $this->twoFactor->codeAt($setup->json('secret'), time());
        $res = $this->actingAs($user)->postJson('/profile/two-factor/confirm', ['code' => $code])->assertOk();
        $this->assertCount(8, $res->json('recovery_codes'));
        $this->assertTrue((bool) $user->fresh()->is_two_factor_enabled);
        $this->assertTrue(UserSecurityEvent::where('user_id', $user->id)->where('event', UserSecurityEvent::TWO_FACTOR_ENABLED)->exists());
        // El secreto nunca viaja en el listado del usuario.
        $this->assertArrayNotHasKey('two_factor_secret', $user->fresh()->toArray());
    }

    public function test_setup_requires_the_current_password() : void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->postJson('/profile/two-factor/setup', ['current_password' => 'mala'])->assertStatus(422);
    }

    public function test_the_challenge_without_a_first_step_is_rejected() : void
    {
        $user = User::factory()->create();
        [$secret] = $this->enableFor($user);

        $this->postJson('/two-factor-challenge', ['code' => $this->twoFactor->codeAt($secret, time())])->assertStatus(422)->assertJson(['restart' => true]);
        $this->assertGuest();
    }

    public function test_the_cli_reset_turns_two_factor_off_and_closes_sessions() : void
    {
        $user = User::factory()->create(['email' => 'perdi@example.com', 'username' => 'perdi']);
        $this->enableFor($user);
        DB::table('sessions')->insert(['id' => 's1', 'user_id' => $user->id, 'payload' => 'p', 'last_activity' => time()]);

        $this->artisan('auth:reset-two-factor', ['login' => 'perdi@example.com'])->assertSuccessful();

        $this->assertFalse((bool) $user->fresh()->is_two_factor_enabled);
        $this->assertDatabaseMissing('sessions', ['id' => 's1']);
        $this->assertTrue(UserSecurityEvent::where('user_id', $user->id)->where('event', UserSecurityEvent::TWO_FACTOR_RESET_BY_ADMIN)->exists());
    }

    public function test_the_secret_is_stored_encrypted() : void
    {
        $user = User::factory()->create();
        [$secret] = $this->enableFor($user);

        $raw = DB::table('users')->where('id', $user->id)->value('two_factor_secret');
        $this->assertNotSame($secret, $raw);
        $this->assertStringNotContainsString($secret, (string) $raw);
    }

    public function test_totp_matches_the_rfc_6238_reference_vector() : void
    {
        // Vector de prueba del RFC 6238 (SHA1): secreto ASCII "12345678901234567890", T=59 s → 94287082 (8 díg.) → 287082 (6 díg.).
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $this->assertSame('287082', $this->twoFactor->codeAt($secret, 59));
        $this->assertSame('081804', $this->twoFactor->codeAt($secret, 1111111109));
    }

    /** Activa 2FA al usuario como lo haría el perfil y devuelve [secret, recovery codes]. */
    private function enableFor(User $user) : array
    {
        $secret = $this->twoFactor->generateSecret();
        $codes = $this->twoFactor->generateRecoveryCodes();
        $user->forceFill([
            'is_two_factor_enabled' => true, 'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => $codes, 'two_factor_confirmed_at' => now(),
        ])->save();

        return [$secret, $codes];
    }
}
