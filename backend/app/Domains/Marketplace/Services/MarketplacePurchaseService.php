<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Services;

use App\Domains\Marketplace\Escrow\Models\Escrow;
use App\Domains\Marketplace\Escrow\Services\EscrowService;
use App\Domains\Marketplace\Models\Listing;
use App\Domains\Marketplace\Models\Order;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Orquesta la compra completa (orden -> escrow -> fondeo -> bloqueo -> liberación) y, si un paso falla,
 * deshace lo ya hecho: cancela la orden/escrow, devuelve los fondos retenidos y reabre el listing. Antes
 * una compra fallida (sin saldo, vendedor sin billetera, activo consumido) dejaba el listing RESERVED para
 * siempre y cualquier cuenta sin saldo podía bloquear publicaciones ajenas.
 */
final class MarketplacePurchaseService
{
    public function __construct(
        private readonly OrderService $orderService,
        private readonly EscrowService $escrowService,
    ) {
    }

    /**
     * Deja la orden, el escrow, los fondos, el activo y el listing como estaban antes de la compra. Nunca
     * lanza: si falla, queda para marketplace:expire, que reintenta la misma limpieza.
     */
    public function compensate(Order $order) : void
    {
        try {
            $escrow = Escrow::where('order_id', $order->id)->first();

            if ($escrow === null) {
                $this->orderService->cancel($order->fresh());

                return;
            }

            match ($escrow->status) {
                Escrow::STATUS_CREATED => $this->escrowService->cancel($escrow),
                Escrow::STATUS_FUNDED,
                Escrow::STATUS_ASSET_LOCKED,
                Escrow::STATUS_READY_TO_SETTLE => $this->escrowService->refund($escrow),
                default => null,
            };
        } catch (Throwable $e) {
            Log::error('[MarketplacePurchase] No se pudo deshacer una compra fallida', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function purchase(Listing $listing, string $buyerId, int $quantity) : Escrow
    {
        $order = $this->orderService->buy($listing, $buyerId, $quantity);

        try {
            $escrow = $this->escrowService->create($order);
            $escrow = $this->escrowService->fund($escrow);
            $escrow = $this->escrowService->lockAsset($escrow);

            return $this->escrowService->release($escrow);
        } catch (Throwable $e) {
            $this->compensate($order);

            throw $e;
        }
    }
}
