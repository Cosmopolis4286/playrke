<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Services\TriviaPvpOptions;
use App\Domains\Games\Trivia\Services\TriviaPvpSettings;
use App\Models\BaseModel;
use App\Models\Currency;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/** Configuración de Trivia PvP editable por el administrador: validación, efecto, historial y permisos. */
class TriviaPvpSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
        $usd = Currency::firstOrCreate(['iso_code' => 'USD'], ['name' => 'Dollar', 'type' => 'FIAT', 'symbol' => '$', 'status' => 'ACTIVE']);
        $usd->update(['status' => 'ACTIVE']);
        config([
            'trivia.pvp.enabled' => false,
            'trivia.pvp.rake_percent' => 10,
            'trivia.pvp.sizes' => [2, 3],
            'trivia.pvp.entries' => ['USD' => [5.0]],
            'trivia.pvp.payouts' => [2 => [100], 3 => [100]],
        ]);
    }

    public function test_invalid_values_are_rejected_and_nothing_is_saved() : void
    {
        $settings = app(TriviaPvpSettings::class);

        $this->assertArrayHasKey('rake_percent', $settings->save($this->valid(['rake_percent' => 45]), '1'));
        $this->assertArrayHasKey('sizes.0', $settings->save($this->valid(['sizes' => [1, 3]]), '1'));
        $this->assertArrayHasKey('payouts', $settings->save($this->valid(['payouts' => ['2' => [60], '3' => [100]]]), '1'), 'no suma 100');
        $this->assertArrayHasKey('payouts', $settings->save($this->valid(['payouts' => ['2' => [100], '3' => [30, 70]]]), '1'), 'un puesto no cobra más que el anterior');
        $this->assertArrayHasKey('payouts', $settings->save($this->valid(['payouts' => ['2' => [50, 50], '3' => [100]]]), '1'), 'más puestos que rivales');
        $this->assertArrayHasKey('entries', $settings->save($this->valid(['entries' => ['XXX' => [5]]]), '1'), 'moneda inexistente');
        $this->assertArrayHasKey('entries.USD.0', $settings->save($this->valid(['entries' => ['USD' => [0]]]), '1'));

        $this->assertFalse($settings->hasOverrides());
        $this->assertSame(0, DB::connection('pgsql_trivia')->table('trivia_pvp_setting_changes')->count());
    }

    public function test_only_admins_can_open_or_change_the_settings() : void
    {
        $player = User::factory()->create();
        $this->assertContains($this->actingAs($player)->get('/trivia-pvp-admin')->getStatusCode(), [302, 403]);
        $this->assertContains($this->actingAs($player)->putJson('/trivia-pvp-admin', $this->valid())->getStatusCode(), [302, 403]);
        $this->assertFalse(app(TriviaPvpSettings::class)->hasOverrides());

        $role = Role::where('name', 'admin')->where('guard_name', 'web')->first();
        if (! $role) {
            $role = new Role(['name' => 'admin', 'guard_name' => 'web', 'prefix' => 'ADMIN', 'type' => 'web', 'status' => true]);
            $role->id = (string) BaseModel::generateSnowflakeId();
            $role->save();
        }
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->actingAs($admin)->get('/trivia-pvp-admin')->assertOk();
        $this->actingAs($admin)->putJson('/trivia-pvp-admin', $this->valid(['rake_percent' => 50]))->assertStatus(422)->assertJsonPath('success', false);
        $this->actingAs($admin)->putJson('/trivia-pvp-admin', $this->valid(['rake_percent' => 12]))->assertOk()->assertJsonPath('settings.rake_percent', 12);
        $this->actingAs($admin)->deleteJson('/trivia-pvp-admin')->assertOk()->assertJsonPath('settings.rake_percent', 10);
    }

    public function test_reset_goes_back_to_the_server_configuration() : void
    {
        $settings = app(TriviaPvpSettings::class);
        $settings->save($this->valid(['rake_percent' => 20]), '1');
        $this->assertSame(20.0, app(TriviaPvpOptions::class)->rakePercent());

        $settings->reset('1');

        $this->assertSame(10.0, app(TriviaPvpOptions::class)->rakePercent());
        $this->assertFalse($settings->hasOverrides());
        $this->assertSame(2, DB::connection('pgsql_trivia')->table('trivia_pvp_setting_changes')->count());
    }

    public function test_saved_values_override_the_configuration_and_leave_an_audit_trail() : void
    {
        $admin = User::factory()->create();

        $errors = app(TriviaPvpSettings::class)->save($this->valid(['rake_percent' => 15, 'sizes' => [2, 4], 'payouts' => ['2' => [100], '4' => [70, 30]]]), (string) $admin->id);

        $this->assertSame([], $errors);
        $options = app(TriviaPvpOptions::class);
        $this->assertSame(15.0, $options->rakePercent());
        $this->assertSame([2, 4], $options->sizes());
        $this->assertSame([['rank' => 1, 'percent' => 0.7], ['rank' => 2, 'percent' => 0.3]], $options->payoutSplit(4));
        $this->assertSame(1, DB::connection('pgsql_trivia')->table('trivia_pvp_setting_changes')->count());

        $history = app(TriviaPvpSettings::class)->history();
        $this->assertSame($admin->username, $history[0]['user']);
        $this->assertSame(10.0, (float) $history[0]['before']['rake_percent']);
        $this->assertSame(15.0, (float) $history[0]['after']['rake_percent']);
    }

    public function test_turning_the_feature_on_requires_the_legal_confirmation_and_enough_questions() : void
    {
        $settings = app(TriviaPvpSettings::class);

        $this->assertArrayHasKey('legal_confirmed', $settings->save($this->valid(['enabled' => true]), '1'));

        $this->assertArrayHasKey('questions', $settings->save($this->valid(['enabled' => true, 'legal_confirmed' => true]), '1'), 'sin preguntas en el banco');

        for ($i = 0; $i < 25; $i++) {
            TriviaQuestion::create(['question_text' => "P{$i}", 'options' => ['A', 'B', 'C', 'D'], 'correct_option_index' => 0, 'is_active' => true]);
        }
        $this->assertSame([], $settings->save($this->valid(['enabled' => true, 'legal_confirmed' => true]), '1'));
        $this->assertTrue(app(TriviaPvpOptions::class)->enabled());

        // Cambiar la comisión con el juego ya encendido no vuelve a pedir la confirmación.
        $this->assertSame([], $settings->save($this->valid(['enabled' => true, 'rake_percent' => 12]), '1'));
    }

    public function test_without_saved_values_the_server_configuration_rules() : void
    {
        $options = app(TriviaPvpOptions::class);

        $this->assertFalse($options->enabled());
        $this->assertSame([2, 3], $options->sizes());
        $this->assertSame(10.0, $options->rakePercent());
        $this->assertFalse(app(TriviaPvpSettings::class)->hasOverrides());
    }

    /** @param array<string, mixed> $override */
    private function valid(array $override = []) : array
    {
        return array_merge([
            'enabled' => false,
            'rake_percent' => 10,
            'sizes' => [2, 3],
            'entries' => ['USD' => [5, 10]],
            'payouts' => ['2' => [100], '3' => [100]],
            'questions' => 7,
            'seconds_per_question' => 15,
        ], $override);
    }
}
