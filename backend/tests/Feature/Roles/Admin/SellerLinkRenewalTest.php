<?php

namespace Tests\Feature\Roles\Admin;

use App\Models\Country;
use App\Models\Currency;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Roles\Commerce;
use App\Models\Roles\Player\External\ExternalPlayer;
use App\Models\Roles\Seller;
use App\Models\Roles\Subsidiary;
use App\Models\Shared\UniqueCode;
use App\Models\User;
use App\Services\Roles\Admin\SellerLinkRenewalService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * El permiso external-players.regenerate-link lo delegan el admin y quienes
 * están por encima del vendedor en la jerarquía; el vendedor solo puede
 * regenerar el enlace de SUS compradores y solo mientras lo tenga vigente.
 */
class SellerLinkRenewalTest extends TestCase
{
    use DatabaseTransactions;

    private static int $idCounter = 0;

    private Country $country;
    private Currency $currency;

    protected function setUp() : void
    {
        parent::setUp();

        DB::statement('SET FOREIGN_KEY_CHECKS=0');

        $this->currency = Currency::firstOrCreate(
            ['iso_code' => 'USD'],
            ['symbol' => '$', 'name' => 'US Dollar', 'type' => 'FIAT', 'decimal_places' => 2, 'status' => 'ACTIVE'],
        );
        $this->country = Country::firstOrCreate(
            ['iso_code_2' => 'TC'],
            ['name' => 'Test Country', 'iso_code_3' => 'TCO', 'status' => 'ACTIVE'],
        );

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['admin', 'superadmin', 'commerce', 'subsidiary', 'seller'] as $name) {
            if (! Role::where('name', $name)->where('guard_name', 'web')->exists()) {
                (new Role)->forceFill(['name' => $name, 'guard_name' => 'web', 'prefix' => $name])->save();
            }
        }

        foreach (['external-players.view', 'external-players.manage', 'external-players.regenerate-link'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        Role::where('name', 'seller')->first()->givePermissionTo('external-players.view');
        foreach (['commerce', 'subsidiary', 'admin'] as $name) {
            Role::where('name', $name)->first()->givePermissionTo(['external-players.view', 'external-players.manage']);
        }
    }

    protected function tearDown() : void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
        parent::tearDown();
    }

    public function test_a_seller_without_manage_cannot_use_the_delegation_endpoints() : void
    {
        [, $commerce] = $this->makeCommerce();
        $seller = $this->makeSeller($commerce);

        $this->actingAs($seller->user)->getJson('/admin/external-players/link-renewal/sellers')->assertStatus(403);
    }

    public function test_admin_can_delegate_to_any_seller() : void
    {
        [, $commerce] = $this->makeCommerce();
        $seller = $this->makeSeller($commerce);
        $admin = User::factory()->create(['country_id' => $this->country->id]);
        $admin->assignRole('admin');

        $this->actingAs($admin)
            ->putJson("/admin/external-players/link-renewal/sellers/{$seller->user_id}", ['enabled' => true])
            ->assertOk();

        $this->assertTrue($seller->user->fresh()->hasPermissionTo('external-players.regenerate-link'));
    }

    public function test_an_expired_delegation_no_longer_works() : void
    {
        [, $commerce] = $this->makeCommerce();
        $seller = $this->makeSeller($commerce);
        $buyer = $this->makeBuyer($seller);

        app(SellerLinkRenewalService::class)->setEnabled($seller->user, true, now()->addDay()->toISOString());
        $seller->user->specificPermissionGrants()->update(['expires_at' => now()->subMinute()]);

        $this->actingAs($seller->user->fresh())->putJson("/admin/external-players/{$buyer->id}/regenerate-link")->assertStatus(403);
    }

    public function test_commerce_above_can_delegate_and_the_seller_then_regenerates_only_their_own_buyers() : void
    {
        [$commerceUser, $commerce] = $this->makeCommerce();
        $seller = $this->makeSeller($commerce);
        $otherSeller = $this->makeSeller($commerce);
        $mine = $this->makeBuyer($seller);
        $notMine = $this->makeBuyer($otherSeller);

        $this->actingAs($commerceUser)
            ->putJson("/admin/external-players/link-renewal/sellers/{$seller->user_id}", ['enabled' => true])
            ->assertOk();

        $old = $mine->link;
        $this->actingAs($seller->user->fresh())->putJson("/admin/external-players/{$mine->id}/regenerate-link")->assertOk();
        $this->assertNotSame($old, $mine->fresh()->link);

        // Ni compradores ajenos, ni bloquear, ni delegar a otros.
        $this->actingAs($seller->user->fresh())->putJson("/admin/external-players/{$notMine->id}/regenerate-link")->assertStatus(403);
        $this->actingAs($seller->user->fresh())->putJson("/admin/external-players/{$mine->id}/toggle-block")->assertStatus(403);
        $this->actingAs($seller->user->fresh())
            ->putJson("/admin/external-players/link-renewal/sellers/{$otherSeller->user_id}", ['enabled' => true])
            ->assertStatus(403);
    }

    public function test_commerce_cannot_delegate_to_a_seller_of_another_commerce() : void
    {
        [$commerceUser] = $this->makeCommerce();
        [, $otherCommerce] = $this->makeCommerce();
        $foreignSeller = $this->makeSeller($otherCommerce);

        $this->actingAs($commerceUser)
            ->putJson("/admin/external-players/link-renewal/sellers/{$foreignSeller->user_id}", ['enabled' => true])
            ->assertStatus(403);
    }

    public function test_listing_is_scoped_to_the_actors_tree_and_reports_the_state() : void
    {
        [$commerceUser, $commerce] = $this->makeCommerce();
        [, $otherCommerce] = $this->makeCommerce();
        $mine = $this->makeSeller($commerce);
        $this->makeSeller($otherCommerce);

        app(SellerLinkRenewalService::class)->setEnabled($mine->user, true);

        $sellers = $this->actingAs($commerceUser)->getJson('/admin/external-players/link-renewal/sellers')
            ->assertOk()->json('sellers');

        $this->assertCount(1, $sellers);
        $this->assertSame((string) $mine->user_id, $sellers[0]['user_id']);
        $this->assertTrue($sellers[0]['enabled']);
    }

    public function test_revoking_takes_the_ability_back() : void
    {
        [$commerceUser, $commerce] = $this->makeCommerce();
        $seller = $this->makeSeller($commerce);
        $buyer = $this->makeBuyer($seller);
        $url = "/admin/external-players/link-renewal/sellers/{$seller->user_id}";

        $this->actingAs($commerceUser)->putJson($url, ['enabled' => true])->assertOk();
        $this->actingAs($seller->user->fresh())->putJson("/admin/external-players/{$buyer->id}/regenerate-link")->assertOk();

        $this->actingAs($commerceUser)->putJson($url, ['enabled' => false])->assertOk();
        $this->actingAs($seller->user->fresh())->putJson("/admin/external-players/{$buyer->id}/regenerate-link")->assertStatus(403);
    }

    public function test_seller_cannot_regenerate_without_the_permission() : void
    {
        [, $commerce] = $this->makeCommerce();
        $seller = $this->makeSeller($commerce);
        $buyer = $this->makeBuyer($seller);

        $this->actingAs($seller->user)->putJson("/admin/external-players/{$buyer->id}/regenerate-link")->assertStatus(403);
    }

    public function test_subsidiary_manages_only_its_own_sellers() : void
    {
        [, $commerce] = $this->makeCommerce();
        [$agencyUser, $agency] = $this->makeSubsidiary($commerce);
        [, $otherAgency] = $this->makeSubsidiary($commerce);
        $mine = $this->makeSeller($commerce, $agency);
        $theirs = $this->makeSeller($commerce, $otherAgency);

        $this->actingAs($agencyUser)->putJson("/admin/external-players/link-renewal/sellers/{$mine->user_id}", ['enabled' => true])->assertOk();
        $this->actingAs($agencyUser)->putJson("/admin/external-players/link-renewal/sellers/{$theirs->user_id}", ['enabled' => true])->assertStatus(403);
    }

    private function makeBuyer(Seller $seller) : ExternalPlayer
    {
        $game = \App\Models\Game::firstOrCreate(['name' => 'BINGO'], ['status' => 'ACTIVE']);

        return ExternalPlayer::create([
            'game_id' => $game->id,
            'room_id' => $this->nextId(),
            'creator_user_id' => $seller->user_id,
            'seller_user_id' => $seller->user_id,
            'room_user_id' => $this->nextId(),
            'link' => Str::random(28),
            'expiration_date' => now()->addDays(3),
            'country_id' => $this->country->id,
            'currency_id' => $this->currency->id,
            'first_name' => 'Ana',
            'last_name' => 'Externa',
            'phone' => '+584120000000',
            'purchase_code_id' => $this->nextId(),
            'status' => 'ACTIVE',
        ]);
    }

    /** @return array{0: User, 1: Commerce} */
    private function makeCommerce() : array
    {
        $user = $this->makeUserWithRole('commerce');

        $commerce = Commerce::create([
            'name' => 'Comercio ' . $user->id,
            'country_id' => $this->country->id,
            'phone' => '+58414' . random_int(1000000, 9999999),
            'user_id' => $user->id,
            'unique_code_id' => UniqueCode::create([
                'rke_code' => 'RKE-' . $this->nextId(),
                'uuid_code' => (string) Str::uuid(),
                'user_id' => $user->id,
                'status' => 'ACTIVE',
            ])->id,
            'commission' => 5.00,
            'status' => 'ACTIVE',
        ]);

        return [$user, $commerce];
    }

    private function makeSeller(Commerce $commerce, ?Subsidiary $subsidiary = null) : Seller
    {
        $user = $this->makeUserWithRole('seller');

        return Seller::create([
            'id' => $this->nextId(),
            'name' => 'Vendedor ' . $user->id,
            'phone' => '+58424' . random_int(1000000, 9999999),
            'commission' => 3.00,
            'user_id' => $user->id,
            'country_id' => $this->country->id,
            'manager_user_id' => $commerce->user_id,
            'subsidiary_id' => $subsidiary?->id,
            'status' => 'ACTIVE',
        ]);
    }

    /** @return array{0: User, 1: Subsidiary} */
    private function makeSubsidiary(Commerce $commerce) : array
    {
        $user = $this->makeUserWithRole('subsidiary');

        $subsidiary = Subsidiary::create([
            'name' => 'Agencia ' . $user->id,
            'commerce_id' => $commerce->id,
            'user_id' => $user->id,
            'country_id' => $this->country->id,
            'currency_id' => $this->currency->id,
            'commission' => 4.00,
            'phone' => '+58414' . random_int(1000000, 9999999),
            'status' => 'ACTIVE',
        ]);

        return [$user, $subsidiary];
    }

    private function makeUserWithRole(string $role) : User
    {
        $user = User::factory()->create(['country_id' => $this->country->id]);
        $user->assignRole($role);

        return $user;
    }

    private function nextId() : string
    {
        return (string) (440000000000000000 + (++self::$idCounter));
    }
}
