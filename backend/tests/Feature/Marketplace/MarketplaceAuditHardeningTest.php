<?php

namespace Tests\Feature\Marketplace;

use App\Domains\Marketplace\Escrow\Models\Escrow;
use App\Domains\Marketplace\Escrow\Services\EscrowService;
use App\Domains\Marketplace\Exceptions\InvalidListingException;
use App\Domains\Marketplace\Inventory\Exceptions\InsufficientAssetQuantityException;
use App\Domains\Marketplace\Inventory\Models\AssetDefinition;
use App\Domains\Marketplace\Inventory\Models\PlayerAsset;
use App\Domains\Marketplace\Inventory\Services\InventoryService;
use App\Domains\Marketplace\Models\Listing;
use App\Domains\Marketplace\Models\Order;
use App\Domains\Marketplace\Services\ListingService;
use App\Domains\Marketplace\Services\MarketplaceExpiryService;
use App\Domains\Marketplace\Services\MarketplacePurchaseService;
use App\Domains\Marketplace\Services\OrderService;
use App\Domains\Wallet\Models\Wallet;
use App\Models\Country;
use App\Models\Currency;
use App\Models\MovementType;
use App\Models\User;
use Database\Seeders\MovementTypeSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;
use Throwable;

class MarketplaceAuditHardeningTest extends TestCase
{
    use RefreshDatabase;
    private User $buyer;
    private User $seller;

    private Currency $usd;

    protected function setUp() : void
    {
        parent::setUp();
        (new MovementTypeSeeder)->run();
        MovementType::forgetCatalogCache();
        Country::factory()->create(['iso_code_2' => 'VE']);
        config(['marketplace.default_fee_percent' => 5.0]);

        $this->usd = Currency::firstOrCreate(['iso_code' => 'USD'], ['name' => 'Dollar', 'type' => 'FIAT', 'status' => 'ACTIVE']);
        $this->seller = User::factory()->create();
        $this->buyer = User::factory()->create();
        Wallet::create(['user_id' => $this->seller->id, 'currency_id' => $this->usd->id, 'balance' => 0, 'status' => 'ACTIVE']);
        Wallet::create(['user_id' => $this->buyer->id, 'currency_id' => $this->usd->id, 'balance' => 1000, 'status' => 'ACTIVE']);
    }

    public function test_buying_the_rest_marks_listing_sold() : void
    {
        [, $listing] = $this->listed(4, 4, 10.0);
        app(MarketplacePurchaseService::class)->purchase($listing->fresh(), (string) $this->buyer()->id, 4);

        $this->assertSame(Listing::STATUS_SOLD, $listing->fresh()->status);
    }

    public function test_daily_listing_limit_is_enforced() : void
    {
        $asset = app(InventoryService::class)->grant($this->definition(), (string) $this->seller->id, 100, 'ADMIN_GRANT');
        for ($i = 0; $i < 50; $i++) {
            Listing::create([
                'seller_id' => $this->seller->id, 'player_asset_id' => $asset->id, 'quantity' => 1, 'price' => 1,
                'currency_id' => $this->usd->id, 'status' => Listing::STATUS_CANCELLED,
            ]);
        }

        $this->expectException(DomainException::class);
        app(ListingService::class)->create($asset->fresh(), (string) $this->seller->id, 1, 10.0, $this->usd->id);
    }

    public function test_double_submit_guard_is_atomic() : void
    {
        Cache::flush();
        $fraud = app(\App\Domains\Marketplace\AntiFraud\MarketplaceFraudService::class);
        $fraud->checkDoubleSubmit('1', '2');

        $this->expectException(DomainException::class);
        $fraud->checkDoubleSubmit('1', '2');
    }

    public function test_expired_listing_is_hidden_and_cannot_be_bought() : void
    {
        $asset = app(InventoryService::class)->grant($this->definition(), (string) $this->seller->id, 1, 'ADMIN_GRANT');
        $listing = app(ListingService::class)->create($asset, (string) $this->seller->id, 1, 10.0, $this->usd->id, now()->addMinute());
        $this->assertSame(1, Listing::active()->count());

        $this->travel(2)->minutes();

        $this->assertSame(0, Listing::active()->count());
        $this->expectException(\App\Domains\Marketplace\Exceptions\ListingNoLongerAvailableException::class);
        app(OrderService::class)->buy($listing->fresh(), (string) $this->buyer()->id, 1);
    }

    public function test_expiry_service_cleans_everything_overdue() : void
    {
        // 1) listing vencido
        $asset = app(InventoryService::class)->grant($this->definition(), (string) $this->seller->id, 1, 'ADMIN_GRANT');
        $expiring = app(ListingService::class)->create($asset, (string) $this->seller->id, 1, 10.0, $this->usd->id, now()->addMinute());

        // 2) escrow fondeado y vencido
        [, $listing] = $this->listed(1, 1, 50.0, $this->definition(false, 'AUD_EXP'));
        $buyer = $this->buyer(500.0);
        $svc = app(EscrowService::class);
        $escrow = $svc->lockAsset($svc->fund($svc->create(app(OrderService::class)->buy($listing->fresh(), (string) $buyer->id, 1))));

        // 3) orden abandonada sin escrow
        [, $listing3] = $this->listed(1, 1, 5.0, $this->definition(false, 'AUD_STALE'));
        $stale = app(OrderService::class)->buy($listing3->fresh(), (string) $this->buyer()->id, 1);

        $this->travel(MarketplaceExpiryService::STALE_ORDER_MINUTES + 5)->minutes();

        $r = app(MarketplaceExpiryService::class)->run();

        $this->assertSame(1, $r['listings']);
        $this->assertSame(1, $r['escrows']);
        $this->assertSame(1, $r['orders']);
        $this->assertSame(0, $r['failed']);
        $this->assertSame(Listing::STATUS_EXPIRED, $expiring->fresh()->status);
        $this->assertSame(Escrow::STATUS_EXPIRED, $escrow->fresh()->status);
        $this->assertSame(500.0, (float) Wallet::where('user_id', $buyer->id)->first()->balance);
        $this->assertSame(Listing::STATUS_ACTIVE, $listing->fresh()->status);
        $this->assertSame(Order::STATUS_CANCELLED, $stale->fresh()->status);
        $this->assertSame(Listing::STATUS_ACTIVE, $listing3->fresh()->status);
    }

    public function test_failed_purchase_reopens_listing_and_cancels_order() : void
    {
        [, $listing] = $this->listed(1, 1, 100.0, $this->definition(false, 'AUD_NS'));
        $poor = $this->buyer(1.0);

        try {
            app(MarketplacePurchaseService::class)->purchase($listing->fresh(), (string) $poor->id, 1);
            $this->fail('Debió fallar por saldo insuficiente');
        } catch (Throwable $e) {
            $this->assertStringContainsString('insuficiente', $e->getMessage());
        }

        $this->assertSame(Listing::STATUS_ACTIVE, $listing->fresh()->status);
        $this->assertSame(Order::STATUS_CANCELLED, Order::first()->status);
        $this->assertSame(Escrow::STATUS_CANCELLED, Escrow::first()->status);

        // Otro comprador con fondos sí puede comprar.
        $ok = app(MarketplacePurchaseService::class)->purchase($listing->fresh(), (string) $this->buyer()->id, 1);
        $this->assertSame(Escrow::STATUS_RELEASED, $ok->status);
    }

    public function test_listed_stock_cannot_be_consumed() : void
    {
        [$asset] = $this->listed(5, 5);

        $this->expectException(InsufficientAssetQuantityException::class);
        app(InventoryService::class)->consume($asset->fresh(), 1);
    }

    public function test_listing_requires_seller_wallet_and_active_currency() : void
    {
        $eur = Currency::firstOrCreate(['iso_code' => 'EUR'], ['name' => 'Euro', 'type' => 'FIAT', 'status' => 'ACTIVE']);
        $asset = app(InventoryService::class)->grant($this->definition(), (string) $this->seller->id, 1, 'ADMIN_GRANT');

        $this->expectException(InvalidListingException::class);
        app(ListingService::class)->create($asset, (string) $this->seller->id, 1, 10.0, $eur->id);
    }

    public function test_lock_rejects_asset_no_longer_owned_by_seller() : void
    {
        [$asset] = $this->listed(1, 1, 10.0, $this->definition(false, 'AUD_OWN'));
        PlayerAsset::where('id', $asset->id)->update(['owner_id' => $this->buyer->id]);

        $this->expectException(\App\Domains\Marketplace\Inventory\Exceptions\AssetNotAvailableException::class);
        app(InventoryService::class)->lock($asset->fresh(), '123', 1, (string) $this->seller->id);
    }

    public function test_partial_purchase_settles_fragment_and_keeps_listing_active() : void
    {
        [$asset, $listing] = $this->listed(10, 10, 10.0);
        $buyer = $this->buyer();

        $escrow = app(MarketplacePurchaseService::class)->purchase($listing->fresh(), (string) $buyer->id, 3);

        $this->assertSame(Escrow::STATUS_RELEASED, $escrow->status);
        $this->assertSame(Listing::STATUS_ACTIVE, $listing->fresh()->status);
        $this->assertSame(7, $listing->fresh()->quantity);
        $this->assertSame(3, (int) PlayerAsset::where('owner_id', $buyer->id)->sum('quantity'));
        $this->assertSame(7, (int) PlayerAsset::where('owner_id', $this->seller->id)->where('status', PlayerAsset::STATUS_AVAILABLE)->sum('quantity'));
        $this->assertSame(0, PlayerAsset::where('status', PlayerAsset::STATUS_LOCKED)->count());
        $this->assertEqualsWithDelta(28.5, (float) Wallet::where('user_id', $this->seller->id)->first()->balance, 0.001);
    }

    public function test_refund_of_partial_purchase_merges_fragment_back() : void
    {
        [$asset, $listing] = $this->listed(10, 10, 10.0);
        $buyer = $this->buyer();
        $svc = app(EscrowService::class);

        $order = app(OrderService::class)->buy($listing->fresh(), (string) $buyer->id, 3);
        $escrow = $svc->lockAsset($svc->fund($svc->create($order)));
        $svc->refund($escrow);

        $this->assertSame(10, (int) PlayerAsset::where('owner_id', $this->seller->id)->where('status', PlayerAsset::STATUS_AVAILABLE)->sum('quantity'));
        $this->assertSame(0, PlayerAsset::where('status', PlayerAsset::STATUS_LOCKED)->count());
        $this->assertSame(Listing::STATUS_ACTIVE, $listing->fresh()->status);
        $this->assertSame(1000.0, (float) Wallet::where('user_id', $buyer->id)->first()->balance);
    }

    public function test_remaining_stock_can_still_be_listed() : void
    {
        [$asset] = $this->listed(5, 3);

        $second = app(ListingService::class)->create($asset->fresh(), (string) $this->seller->id, 2, 10.0, $this->usd->id);
        $this->assertSame(Listing::STATUS_ACTIVE, $second->status);
    }

    public function test_same_stock_cannot_be_listed_twice() : void
    {
        [$asset] = $this->listed(5, 5);

        $this->expectException(InvalidListingException::class);
        app(ListingService::class)->create($asset->fresh(), (string) $this->seller->id, 3, 10.0, $this->usd->id);
    }

    private function buyer(float $balance = 1000.0) : User
    {
        $u = User::factory()->create();
        Wallet::create(['user_id' => $u->id, 'currency_id' => $this->usd->id, 'balance' => $balance, 'status' => 'ACTIVE']);

        return $u;
    }

    private function definition(bool $stackable = true, string $code = 'AUD_DEF') : AssetDefinition
    {
        return AssetDefinition::create([
            'code' => $code, 'name' => 'Audit item', 'category' => AssetDefinition::CATEGORY_EQUIPMENT, 'stackable' => $stackable,
            'tradable' => true, 'transferable' => true, 'consumable' => true,
            'marketplace_enabled' => true, 'status' => AssetDefinition::STATUS_ACTIVE,
        ]);
    }

    private function listed(int $stock, int $qty, float $price = 10.0, ?AssetDefinition $def = null) : array
    {
        $asset = app(InventoryService::class)->grant($def ?? $this->definition(), (string) $this->seller->id, $stock, 'ADMIN_GRANT');
        $listing = app(ListingService::class)->create($asset, (string) $this->seller->id, $qty, $price, $this->usd->id);

        return [$asset, $listing];
    }
}
