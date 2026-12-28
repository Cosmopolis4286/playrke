<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Models\Role;
use App\Models\User;
use App\Services\ExchangeRate\ExchangeRateApiService;
use App\Services\Menu\SidebarMenuService;
use App\Services\Roles\RoleUserService;
use App\Support\Cache\CacheStats;
use App\Support\Cache\ResilientCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CachePerformanceTest extends TestCase
{
    use RefreshDatabase;

    private function day() : string
    {
        return now()->format('Y-m-d');
    }

    private function userWithRole(string $name) : User
    {
        $role = Role::where('name', $name)->first();
        if (! $role) {
            $role = new Role(['name' => $name, 'guard_name' => 'web', 'prefix' => $name, 'type' => 'web']);
            $role->id = Role::generateSnowflakeId();
            $role->save();
        }
        $user = User::factory()->create();
        $user->assignRole($name);

        return $user;
    }

    public function test_a_failing_source_is_not_called_again_during_the_backoff_and_the_last_good_value_is_served() : void
    {
        $calls = 0;
        $ok = true;
        $source = function() use (&$calls, &$ok) {
            $calls++;

            return $ok ? ['USD' => 1] : null;
        };

        $this->assertSame(['USD' => 1], ResilientCache::remember('rates:test', 60, $source));
        $this->assertSame(1, $calls);

        Cache::forget('rates:test');
        $ok = false;
        $this->assertSame(['USD' => 1], ResilientCache::remember('rates:test', 60, $source), 'Sirve el último valor bueno.');
        $this->assertSame(2, $calls);

        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(['USD' => 1], ResilientCache::remember('rates:test', 60, $source));
        }
        $this->assertSame(2, $calls, 'Tras el fallo no se vuelve a llamar a la fuente durante el backoff.');
        $this->assertGreaterThanOrEqual(5, CacheStats::get('stale_served', $this->day()));
        $this->assertSame(1, CacheStats::get('external_failures', $this->day()));
    }

    public function test_only_one_process_queries_the_source_at_a_time() : void
    {
        Cache::put('rates:lock:stale', 'viejo', 600);
        $lock = Cache::lock('rates:lock:lock', 15);
        $this->assertTrue($lock->get());

        $called = false;
        $value = ResilientCache::remember('rates:lock', 60, function() use (&$called) {
            $called = true;

            return 'nuevo';
        });

        $this->assertSame('viejo', $value);
        $this->assertFalse($called, 'Quien no tiene el candado no espera el timeout de la fuente.');
        $lock->release();
    }

    public function test_the_exchange_rate_api_survives_the_provider_going_down() : void
    {
        Cache::flush();
        Http::fakeSequence()->push(['rates' => ['BRL' => 5.2]])->pushStatus(500);
        $service = app(ExchangeRateApiService::class);

        $this->assertSame(['BRL' => 5.2], $service->fetch());
        Cache::forget('exchange_rate:external_api:binance');
        $this->assertSame(['BRL' => 5.2], $service->fetch(), 'Con el proveedor caído se sirve la reserva.');
        $this->assertSame(['BRL' => 5.2], $service->fetch());
        Http::assertSentCount(2);
    }

    public function test_menu_badges_are_cached_for_a_few_seconds() : void
    {
        config(['performance.badge_cache_seconds' => 30]);
        Cache::flush();
        $menu = app(SidebarMenuService::class);

        $this->assertSame(0, $menu->pendingStopWordsCount());
        DB::table('stop_words')->insert(['id' => 1, 'category_id' => 1, 'letter' => 'A', 'word' => 'x', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(0, $menu->pendingStopWordsCount(), 'Dentro del TTL no vuelve a contar.');

        config(['performance.badge_cache_seconds' => 0]);
        $this->assertSame(1, $menu->pendingStopWordsCount(), 'Con 0 no cachea.');
    }

    public function test_the_active_role_is_resolved_once_per_request_when_memoized() : void
    {
        config(['performance.memoize_roles' => true]);
        $user = $this->userWithRole('admin');
        $service = app(RoleUserService::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $service->getActiveUserRolePrefix((int) $user->id);
        $first = count(DB::getQueryLog());
        $service->getActiveUserRolePrefix((int) $user->id);
        $service->getActiveUserRolePrefix((int) $user->id);

        $this->assertGreaterThan(0, $first);
        $this->assertCount($first, DB::getQueryLog(), 'Las siguientes llamadas no consultan la base.');
    }

    public function test_double_submit_is_atomic() : void
    {
        $fraud = app(\App\Domains\Wallet\Services\WalletFraudService::class);

        $fraud->checkDoubleSubmit('w1', 10.5, 'DEPOSIT');
        $this->expectException(\App\Domains\Wallet\Exceptions\WalletDomainException::class);
        $fraud->checkDoubleSubmit('w1', 10.5, 'DEPOSIT');
    }

    public function test_cache_reads_are_sampled_into_daily_counters() : void
    {
        config(['performance.cache_sample_every' => 1]);
        Cache::flush();
        Cache::get('nada:aqui');
        Cache::put('algo', 1, 60);
        Cache::get('algo');

        $this->assertSame(1, CacheStats::get('misses', $this->day()));
        $this->assertSame(1, CacheStats::get('hits', $this->day()));
    }

    public function test_the_performance_overview_has_only_numbers_and_needs_audit_permission() : void
    {
        $admin = $this->userWithRole('admin');
        foreach (['users.view', 'audit.view'] as $p) {
            $admin->givePermissionTo($p);
        }
        CacheStats::hit('stale_served', 3);
        Cache::forget('performance:overview');

        $res = $this->actingAs($admin)->getJson('/admin/performance/overview')->assertOk();
        $this->assertSame(3, $res->json('totals.stale_served'));
        $this->assertCount(14, $res->json('by_day'));
        $this->assertArrayHasKey('redis', $res->json());

        $plain = $this->userWithRole('customer');
        $this->actingAs($plain)->getJson('/admin/performance/overview')->assertForbidden();
    }
}
