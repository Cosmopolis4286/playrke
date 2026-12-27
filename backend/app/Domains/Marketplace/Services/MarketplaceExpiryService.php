<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Services;

use App\Domains\Marketplace\Escrow\Models\Escrow;
use App\Domains\Marketplace\Escrow\Services\EscrowService;
use App\Domains\Marketplace\Models\Order;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Limpieza periódica del marketplace (comando marketplace:expire): expira listings vencidos, cancela o
 * reembolsa escrows que superaron su plazo y libera órdenes que quedaron a medias. Es la red de seguridad
 * de MarketplacePurchaseService::compensate() cuando el proceso muere a mitad de una compra.
 */
final class MarketplaceExpiryService
{
    /** Una orden PENDING sin escrow más antigua que esto se considera abandonada (minutos). */
    public const STALE_ORDER_MINUTES = 30;

    private const BATCH = 200;

    public function __construct(
        private readonly ListingService $listingService,
        private readonly EscrowService $escrowService,
        private readonly MarketplacePurchaseService $purchaseService,
    ) {
    }

    /** @return array{listings: int, escrows: int, orders: int, failed: int} */
    public function run() : array
    {
        $failed = 0;

        $listings = $this->listingService->expireDue();

        $escrows = 0;
        $overdue = Escrow::whereIn('status', [
            Escrow::STATUS_CREATED,
            Escrow::STATUS_FUNDED,
            Escrow::STATUS_ASSET_LOCKED,
            Escrow::STATUS_READY_TO_SETTLE,
        ])->where('expires_at', '<=', now())->orderBy('expires_at')->limit(self::BATCH)->get();

        foreach ($overdue as $escrow) {
            try {
                $this->escrowService->expire($escrow);
                $escrows++;
            } catch (Throwable $e) {
                $failed++;
                Log::error('[MarketplaceExpiry] No se pudo expirar un escrow', ['escrow_id' => $escrow->id, 'error' => $e->getMessage()]);
            }
        }

        $orders = 0;
        $stale = Order::where('status', Order::STATUS_PENDING)
            ->where('created_at', '<=', now()->subMinutes(self::STALE_ORDER_MINUTES))
            ->orderBy('created_at')->limit(self::BATCH)->get();

        foreach ($stale as $order) {
            $this->purchaseService->compensate($order);
            $orders++;
        }

        return ['listings' => $listings, 'escrows' => $escrows, 'orders' => $orders, 'failed' => $failed];
    }
}
