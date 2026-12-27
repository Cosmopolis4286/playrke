<?php

namespace Tests\Feature\Security;

use App\Models\TosVersion;
use App\Models\User;
use App\Models\UserConsentEvent;
use App\Models\UserSecurityEvent;
use App\Services\TosService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SecurityEventsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_admin_overview_user_events_and_own_activity() : void
    {
        $user = User::factory()->create(['status' => 'ACTIVE']);
        // El limitador de login es por usuario+IP: 5 fallos desde IPs distintas no lo disparan.
        foreach (range(1, 5) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.1.0.{$i}"])->postJson('/login', ['login' => $user->username, 'password' => 'mala'])->assertStatus(422);
        }
        $this->postJson('/login', ['login' => $user->username, 'password' => 'password'])->assertOk();

        $admin = $this->admin();
        $overview = $this->actingAs($admin)->getJson('/admin/security/overview')->assertOk();
        $overview->assertJsonPath('logins.failed', 5)->assertJsonPath('logins.ok', 1)
            ->assertJsonPath('failed_by_account.0.username', $user->username)
            ->assertJsonPath('failed_by_account.0.suspicious', true);
        $this->assertCount(5, $overview->json('failed_by_ip'));

        $this->actingAs($admin)->getJson("/admin/security/users/{$user->getRouteKey()}/events")
            ->assertOk()->assertJsonPath('user.username', $user->username)->assertJsonCount(6, 'events');

        // El usuario ve su propia actividad; otro usuario sin permiso no ve la administración.
        $this->actingAs($user)->getJson('/profile/security-activity')->assertOk()->assertJsonCount(6, 'events');
        $this->actingAs($user)->getJson('/admin/security/overview')->assertStatus(403);
    }

    public function test_login_events_are_recorded_and_flag_new_ips() : void
    {
        $user = User::factory()->create(['status' => 'ACTIVE']);

        // Contraseña mala de un usuario existente y de un identificador desconocido.
        $this->postJson('/login', ['login' => $user->username, 'password' => 'mala'])->assertStatus(422);
        $this->postJson('/login', ['login' => 'no-existe-xyz', 'password' => 'mala'])->assertStatus(422);

        $known = UserSecurityEvent::where('event', 'login_failed')->where('user_id', $user->id)->first();
        $this->assertNotNull($known);
        $this->assertNull($known->identifier);
        $unknown = UserSecurityEvent::where('event', 'login_failed')->whereNull('user_id')->first();
        $this->assertSame('no-existe-xyz', $unknown->identifier);

        // Primer acceso: no es «IP nueva»; desde otra IP sí; repetir esa IP ya no.
        foreach (['10.0.0.1', '10.0.0.2', '10.0.0.2'] as $ip) {
            auth()->forgetGuards();
            $this->flushSession();
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/login', ['login' => $user->username, 'password' => 'password'])->assertOk();
        }

        $ok = UserSecurityEvent::where('user_id', $user->id)->where('event', 'login_success')->orderBy('created_at')->orderBy('id')->get();
        $this->assertSame([false, true, false], $ok->pluck('is_new_ip')->all());
        $this->assertNotNull($ok->first()->device);
    }

    public function test_password_change_is_recorded_without_secrets() : void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->patchJson('/profile/password', [
            'current_password' => 'password',
            'new_password' => 'new-password-123x',
            'new_password_confirmation' => 'new-password-123x',
        ])->assertOk();

        $event = UserSecurityEvent::where('user_id', $user->id)->where('event', 'password_changed')->first();
        $this->assertNotNull($event);
        $this->assertStringNotContainsString('new-password-123x', json_encode($event->toArray()));
    }

    public function test_tos_acceptance_keeps_every_version_as_history() : void
    {
        $user = User::factory()->create();
        $v1 = TosVersion::create(['version' => '9.1', 'title' => 'T1', 'content_key' => 'k1', 'status' => 'ACTIVE', 'effective_at' => now()->subDay()]);
        app(TosService::class)->invalidateCache();
        app(TosService::class)->accept($user, '10.0.0.5');

        $v1->update(['status' => 'INACTIVE']);
        TosVersion::create(['version' => '9.2', 'title' => 'T2', 'content_key' => 'k2', 'status' => 'ACTIVE', 'effective_at' => now()]);
        app(TosService::class)->invalidateCache();
        app(TosService::class)->accept($user->fresh(), '10.0.0.5');

        $this->assertSame(['9.1', '9.2'], UserConsentEvent::where('user_id', $user->id)->orderBy('created_at')->orderBy('id')->pluck('document_version')->all());
        $this->assertSame('9.2', $user->fresh()->tos_accepted_version);
    }

    private function admin() : User
    {
        Permission::firstOrCreate(['name' => 'users.view', 'guard_name' => 'web']);
        $admin = User::factory()->create();
        $admin->givePermissionTo('users.view');

        return $admin;
    }
}
