<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Services;

use App\Domains\Marketplace\AntiFraud\MarketplaceFraudService;
use App\Domains\Marketplace\Exceptions\InvalidListingException;
use App\Domains\Marketplace\Exceptions\ListingNoLongerAvailableException;
use App\Domains\Marketplace\Inventory\Models\PlayerAsset;
use App\Domains\Marketplace\Models\Listing;
use App\Domains\Wallet\Services\WalletService;
use App\Models\Currency;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Gestiona el ciclo de vida de un Listing. No bloquea el PlayerAsset — eso
 * ocurre recién cuando una Order avanza a escrow (Fase 3, EscrowService::lockAsset()).
 * Mientras el listing está ACTIVE, el vendedor conserva el asset disponible
 * para otras cosas (ej. usarlo en juego) hasta que alguien lo compre.
 */
final class ListingService
{
    public function __construct(
        private readonly MarketplaceFraudService $fraudService,
        private readonly WalletService $walletService,
    ) {
    }

    /**
     * Cancela un listing ACTIVE. No afecta ninguna Order — en esta fase un
     * listing con una Order PENDING ya está en RESERVED, no ACTIVE, así que
     * un vendedor no puede cancelar por debajo de una compra en curso.
     */
    public function cancel(Listing $listing) : Listing
    {
        $affected = Listing::where('id', $listing->id)
            ->where('status', Listing::STATUS_ACTIVE)
            ->update(['status' => Listing::STATUS_CANCELLED]);

        if ($affected === 0) {
            throw new ListingNoLongerAvailableException('El listing ya no está activo.');
        }

        return $listing->fresh();
    }

    /**
     * Crea un listing en estado ACTIVE directamente (sin paso DRAFT
     * intermedio en esta fase — el borrador solo tiene sentido cuando exista
     * un flujo de edición previo a publicar, fuera de alcance todavía).
     */
    public function create(PlayerAsset $asset, string $sellerId, int $quantity, float $price, string $currencyId, ?DateTimeInterface $expiresAt = null) : Listing
    {
        $this->fraudService->checkListingVelocity($sellerId);

        if ($price <= 0) {
            throw new InvalidListingException('El precio debe ser mayor a 0.');
        }

        if ($quantity < 1) {
            throw new InvalidListingException('La cantidad a publicar excede la disponible.');
        }

        $currency = Currency::find($currencyId);
        if (! $currency || $currency->status !== 'ACTIVE') {
            throw new InvalidListingException('La moneda seleccionada no está disponible.');
        }

        // Quien cobra necesita una billetera activa en esa moneda: si no, la venta fallaría al liquidar.
        if (! $this->walletService->findActiveWallet($sellerId, $currencyId)) {
            throw new InvalidListingException('Necesitas una billetera activa en esa moneda para vender.');
        }

        return DB::transaction(function() use ($asset, $sellerId, $quantity, $price, $currencyId, $expiresAt) {
            // Bloqueo del activo: dos publicaciones simultáneas del mismo stock se serializan aquí.
            $locked = PlayerAsset::where('id', $asset->id)->lockForUpdate()->first();

            if (! $locked || (string) $locked->owner_id !== $sellerId) {
                throw new InvalidListingException('Solo el dueño del activo puede publicarlo.');
            }

            if (! $locked->isAvailable()) {
                throw new InvalidListingException('El activo no está disponible para publicar.');
            }

            if (! $locked->assetDefinition->canBeListedOnMarketplace()) {
                throw new InvalidListingException('Este tipo de activo no puede publicarse en el marketplace.');
            }

            // Lo ya publicado (activo o en compra) está comprometido: no se puede publicar dos veces el mismo stock.
            $alreadyListed = (int) Listing::where('player_asset_id', $locked->id)
                ->whereIn('status', [Listing::STATUS_ACTIVE, Listing::STATUS_RESERVED])
                ->sum('quantity');

            if ($quantity > $locked->quantity - $alreadyListed) {
                throw new InvalidListingException('La cantidad a publicar excede la disponible (parte ya está publicada).');
            }

            return Listing::create([
                'seller_id' => $sellerId,
                'player_asset_id' => $locked->id,
                'quantity' => $quantity,
                'price' => $price,
                'currency_id' => $currencyId,
                'status' => Listing::STATUS_ACTIVE,
                'expires_at' => $expiresAt,
            ]);
        });
    }

    /**
     * Expira listings ACTIVE vencidos. Pensado para un scheduled command
     * (fuera de alcance de esta fase) — expuesto aquí como unidad reutilizable.
     */
    public function expireDue() : int
    {
        return DB::transaction(fn () => Listing::where('status', Listing::STATUS_ACTIVE)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->update(['status' => Listing::STATUS_EXPIRED]));
    }
}
