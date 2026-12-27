<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Services;

use App\Domains\Marketplace\AntiFraud\MarketplaceFraudService;
use App\Domains\Marketplace\Exceptions\InvalidListingException;
use App\Domains\Marketplace\Exceptions\ListingNoLongerAvailableException;
use App\Domains\Marketplace\Inventory\Models\PlayerAsset;
use App\Domains\Marketplace\Models\Listing;
use App\Domains\Marketplace\Models\Order;
use App\Domains\Wallet\Services\WalletService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * OrderService::buy() es el único punto de entrada para comprar un listing.
 * Ver MARKETPLACE_ARCHITECTURE_AUDIT.md secciones 8 y 18: la reserva del
 * listing es un UPDATE ... WHERE status='ACTIVE' — 0 filas afectadas
 * significa que otro comprador ganó la carrera (o el vendedor canceló) en
 * el instante entre leer el listing y comprarlo, nunca una excepción a
 * ignorar.
 *
 * Esta fase (2) NO mueve dinero ni bloquea el PlayerAsset — solo reserva el
 * listing y crea la Order en PENDING. EscrowService (Fase 3) es quien
 * continúa el flujo (fund -> lockAsset -> release) tomando esta Order.
 */
final class OrderService
{
    public function __construct(
        private readonly MarketplaceFeeService $feeService,
        private readonly MarketplaceFraudService $fraudService,
        private readonly WalletService $walletService,
    ) {
    }

    public function buy(Listing $listing, string $buyerId, int $quantity) : Order
    {
        if ($quantity < 1) {
            throw new InvalidListingException('La cantidad solicitada excede la publicada.');
        }

        if ($this->fraudService->isSelfTrade($buyerId, (string) $listing->seller_id)) {
            throw new InvalidListingException('No puedes comprar tu propio listing.');
        }

        $this->fraudService->checkDoubleSubmit($buyerId, (string) $listing->id);

        $order = DB::transaction(function() use ($listing, $buyerId, $quantity) {
            // Fila del listing bloqueada: la reserva y las comprobaciones son una sola decisión atómica.
            $fresh = Listing::where('id', $listing->id)->lockForUpdate()->first();

            if (! $fresh || $fresh->status !== Listing::STATUS_ACTIVE
                || ($fresh->expires_at !== null && $fresh->expires_at->isPast())) {
                throw new ListingNoLongerAvailableException('Este listing ya no está disponible.');
            }

            if ($quantity > $fresh->quantity) {
                throw new InvalidListingException('La cantidad solicitada excede la publicada.');
            }

            // Fallar antes de reservar: sin billetera del vendedor la liquidación no podría completarse.
            if (! $this->walletService->findActiveWallet((string) $fresh->seller_id, (string) $fresh->currency_id)) {
                throw new ListingNoLongerAvailableException('El vendedor no puede recibir pagos ahora mismo.');
            }

            $asset = PlayerAsset::where('id', $fresh->player_asset_id)->first();
            if (! $asset || ! $asset->isAvailable()
                || (string) $asset->owner_id !== (string) $fresh->seller_id
                || $asset->quantity < $quantity) {
                throw new ListingNoLongerAvailableException('El activo ya no está disponible.');
            }

            $fresh->status = Listing::STATUS_RESERVED;
            $fresh->save();

            $totalAmount = round($fresh->price * $quantity, 2);
            $feeAmount = $this->feeService->calculate($fresh, $totalAmount);

            return Order::create([
                'listing_id' => $fresh->id,
                'buyer_id' => $buyerId,
                'quantity' => $quantity,
                'price' => $fresh->price,
                'fee_amount' => $feeAmount,
                'status' => Order::STATUS_PENDING,
            ]);
        });

        // Señales de fraude: nunca bloquean la compra ya confirmada — solo
        // se registran para revisión de admin (ver docblock de
        // MarketplaceFraudService sobre bloqueo automático vs. señal).
        if ($this->fraudService->detectCircularTrade($order->fresh(['listing.playerAsset']))) {
            Log::warning('[MarketplaceFraudService] Posible operación circular detectada', [
                'order_id' => $order->id,
                'buyer_id' => $buyerId,
                'seller_id' => $listing->seller_id,
            ]);
        }

        if ($this->fraudService->isAnomalousPrice((string) $listing->playerAsset->asset_definition_id, (float) $order->price)) {
            Log::warning('[MarketplaceFraudService] Precio anómalo detectado', [
                'order_id' => $order->id,
                'listing_id' => $listing->id,
                'price' => $order->price,
            ]);
        }

        return $order;
    }

    /**
     * Cancela una Order PENDING (antes de que exista escrow, Fase 3) y
     * revierte el listing a ACTIVE. Una vez que la Order avanza a ESCROW,
     * la cancelación pasa por EscrowService::cancel()/refund(), no por aquí.
     */
    public function cancel(Order $order) : Order
    {
        return DB::transaction(function() use ($order) {
            $affected = Order::where('id', $order->id)
                ->where('status', Order::STATUS_PENDING)
                ->update(['status' => Order::STATUS_CANCELLED]);

            if ($affected === 0) {
                throw new DomainException('La orden ya no está pendiente.');
            }

            Listing::where('id', $order->listing_id)
                ->where('status', Listing::STATUS_RESERVED)
                ->update(['status' => Listing::STATUS_ACTIVE]);

            return $order->fresh();
        });
    }
}
