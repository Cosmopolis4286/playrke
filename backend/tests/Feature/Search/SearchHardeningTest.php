<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletMovement;
use App\Models\Currency;
use App\Models\Role;
use App\Models\User;
use App\Support\Search\SearchStats;
use App\Support\Search\SearchTerm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class SearchHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp() : void
    {
        parent::setUp();

        $this->admin = $this->userWithRole('admin');
        foreach (['users.view', 'users.export', 'wallet.movements.view', 'wallet.movements.manage', 'wallet.movements.export'] as $p) {
            $this->admin->givePermissionTo($p);
        }
        RateLimiter::clear('search:' . $this->admin->id);
    }

    private function userWithRole(string $name, array $attrs = []) : User
    {
        $role = Role::where('name', $name)->first();
        if (! $role) {
            $role = new Role(['name' => $name, 'guard_name' => 'web', 'prefix' => $name, 'type' => 'web']);
            $role->id = Role::generateSnowflakeId();
            $role->save();
        }
        $user = User::factory()->create($attrs);
        $user->assignRole($name);

        return $user;
    }

    // ── A: término, comodines y prefijo ───────────────────────────────────

    public function test_the_search_term_is_cleaned_bounded_and_escaped() : void
    {
        $this->assertNull(SearchTerm::clean(['a' => 'b']));
        $this->assertNull(SearchTerm::clean('a'));
        $this->assertSame('juan perez', SearchTerm::clean("  ju\u{200B}an   perez "));
        $this->assertSame(100, mb_strlen((string) SearchTerm::clean(str_repeat('x', 500))));
        $this->assertSame('50\\%\\_\\\\%', SearchTerm::prefix('50%_\\'));
        $this->assertSame('%a\\%b%', SearchTerm::contains('a%b'));
    }

    public function test_wildcards_typed_by_the_user_are_text_not_patterns() : void
    {
        User::factory()->create(['username' => 'alpha_user']);
        User::factory()->create(['username' => 'betauser']);

        $this->actingAs($this->admin)->getJson('/admin/user/fetch-list?search=%25a')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->admin)->getJson('/admin/user/fetch-list?search=alpha_u')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_the_admin_user_search_matches_word_prefixes_across_name_columns() : void
    {
        User::factory()->create(['first_name' => 'Juan', 'last_name' => 'Perez', 'username' => 'jp_one', 'email' => 'jp1@example.test']);
        User::factory()->create(['first_name' => 'Maria', 'last_name' => 'Gonzalez Perez', 'username' => 'mg_two', 'email' => 'mg2@example.test']);

        $names = fn (string $q) => collect($this->actingAs($this->admin)->getJson('/admin/user/fetch-list?search=' . urlencode($q))->assertOk()->json('data'))->pluck('username')->all();

        $this->assertSame(['jp_one'], $names('juan perez'));
        $this->assertSame(['jp_one'], $names('jp1@'));
        $this->assertSame([], $names('perez ju_'));
        $this->assertSame([], $names('erez'), 'Por prefijo, «erez» ya no encuentra «Perez».');

        config(['search.contains' => true]);
        $this->assertContains('jp_one', $names('erez'));
    }

    public function test_wallet_search_uses_prefix_for_reference_and_the_last_eight_digits_for_the_id() : void
    {
        $player = User::factory()->create();
        $currency = Currency::firstOrCreate(['iso_code' => 'USD'], ['name' => 'Dollar', 'type' => 'FIAT']);
        $wallet = Wallet::create(['user_id' => $player->id, 'currency_id' => $currency->id, 'balance' => 1, 'bonus_balance' => 0, 'status' => 'ACTIVE']);
        $make = fn (array $a = []) => WalletMovement::create($a + ['wallet_id' => $wallet->id, 'user_id' => $player->id, 'type' => WalletMovement::TYPE_DEPOSIT, 'status' => WalletMovement::STATUS_PENDING, 'amount' => 5, 'balance_before' => 1, 'balance_after' => 1]);
        $withRef = $make(['reference_id' => 'BANK-998877']);
        $other = $make();

        $ids = fn (string $q) => collect($this->actingAs($this->admin)->getJson('/wallet-movements/fetch?search=' . urlencode($q))->assertOk()->json('data'))->pluck('id')->map('strval')->all();

        $this->assertSame([(string) $withRef->id], $ids('BANK-9988'));
        $this->assertSame([], $ids('9988'), 'La referencia se busca por prefijo.');
        $this->assertContains((string) $other->id, $ids(substr((string) $other->id, -8)));
        $this->assertContains((string) $other->id, $ids((string) $other->id));
        $this->assertNotContains((string) $other->id, $ids(substr((string) $other->id, -4)), 'Menos de 8 dígitos no busca el id.');
    }

    // ── B: frecuencia, página y filtros inválidos ─────────────────────────

    public function test_the_list_middleware_caps_per_page_drops_array_filters_and_bounds_the_term() : void
    {
        Route::middleware('web')->get('/_probe/list', fn (Request $r) => response()->json($r->query()));

        $res = $this->actingAs($this->admin)->getJson('/_probe/list?per_page=100000&status[a]=b&type=x&search=' . str_repeat('z', 400))->assertOk();

        $this->assertSame(100, $res->json('per_page'));
        $this->assertNull($res->json('status'));
        $this->assertSame('x', $res->json('type'));
        $this->assertSame(100, mb_strlen($res->json('search')));
        $this->assertSame(1, SearchStats::get('per_page_clamped', now()->format('Y-m-d')));
        $this->assertSame(1, SearchStats::get('filters_dropped', now()->format('Y-m-d')));
    }

    public function test_an_array_filter_no_longer_breaks_the_wallet_list_with_a_500() : void
    {
        $this->actingAs($this->admin)->getJson('/wallet-movements/fetch?status[a]=b')->assertOk();
    }

    public function test_searches_are_rate_limited_per_person() : void
    {
        config(['search.per_minute' => 3]);

        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($this->admin)->getJson('/admin/user/fetch-list?search=ab')->assertOk();
        }
        $this->actingAs($this->admin)->getJson('/admin/user/fetch-list?search=ab')->assertStatus(429);

        $this->assertSame(1, SearchStats::get('throttled', now()->format('Y-m-d')));
    }

    public function test_the_user_picker_hides_real_names_and_emails_from_non_staff() : void
    {
        User::factory()->create(['username' => 'objetivo1', 'first_name' => 'Nombre', 'last_name' => 'Secreto', 'email' => 'secreto@example.test']);
        $commerce = $this->userWithRole('commerce');

        $own = $this->actingAs($commerce)->getJson('/users/search?search=objetivo')->assertOk();
        $this->assertSame('objetivo1', $own->json('data.0.label'));
        $this->assertStringNotContainsString('Secreto', $own->getContent());
        $this->actingAs($commerce)->getJson('/users/search?search=secreto@')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($commerce)->getJson('/users/search?search=Nombre')->assertOk()->assertJsonCount(0, 'data');

        $staff = $this->actingAs($this->admin)->getJson('/users/search?search=secreto@')->assertOk();
        $this->assertStringContainsString('Nombre Secreto', $staff->json('data.0.label'));
    }

    // ── C: guardia y métricas ─────────────────────────────────────────────

    public function test_no_like_query_in_app_builds_its_pattern_from_unescaped_input() : void
    {
        $offenders = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path())) as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            foreach (file($file->getPathname()) as $i => $line) {
                if (preg_match("/'(like|LIKE|ilike)'/", $line) && preg_match('/"%\{\$|\'%\' \. \$/', $line) && ! str_contains($line, 'SearchTerm')) {
                    $offenders[] = $file->getPathname() . ':' . ($i + 1);
                }
            }
        }

        $this->assertSame([], $offenders, 'Usa App\Support\Search\SearchTerm::contains()/prefix() para armar patrones LIKE.');
    }

    public function test_the_search_overview_has_only_numbers() : void
    {
        SearchStats::hit('slow');
        SearchStats::hit('throttled');
        Cache::forget('search:overview');

        $res = $this->actingAs($this->admin)->getJson('/admin/search/overview')->assertOk();

        $this->assertSame(1, $res->json('totals.slow'));
        $this->assertSame(1, $res->json('totals.throttled'));
        $this->assertSame('prefijo', $res->json('config.mode'));
        $this->assertCount(14, $res->json('by_day'));
    }
}
