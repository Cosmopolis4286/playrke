<?php

namespace App\Services\Jackpot;

use App\Contracts\JackpotMovementRepositoryInterface;
use App\Contracts\JackpotRepositoryInterface;
use App\Models\Jackpot;
use App\Models\JackpotMovement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Libro del jackpot: aportes por venta (contribute), entrega a ganadores
 * (award) y reversión de aportes reembolsados (reverseContribution). Mismo
 * patrón que PlatformWalletService::creditRke(): transacción y lockForUpdate
 * para mantener el saldo y su movimiento inseparables incluso ante escrituras
 * concurrentes. Cada movimiento queda en jackpot_movements; award y
 * reverseContribution son idempotentes por clave.
 */
final class JackpotLedgerService
{
    public function __construct(
        private readonly JackpotRepositoryInterface $jackpots,
        private readonly JackpotMovementRepositoryInterface $movements,
    ) {
    }

    public function contribute(
        string $jackpotTypeId,
        float $amount,
        ?string $roomId = null,
        ?string $description = null,
        ?array $metadata = null,
    ) : void {
        if ($amount <= 0) {
            return;
        }

        DB::transaction(function() use ($jackpotTypeId, $amount, $roomId, $description, $metadata) {
            $jackpot = $this->jackpots->firstOrCreateByType($jackpotTypeId);
            $locked = Jackpot::query()->whereKey($jackpot->id)->lockForUpdate()->firstOrFail();
            $balanceBefore = (float) $locked->amount;

            $this->jackpots->incrementAmount((string) $locked->id, $amount);
            $locked->refresh();

            $this->movements->record([
                'jackpot_id' => (string) $locked->id,
                'room_id' => $roomId,
                'type' => JackpotMovement::TYPE_CONTRIBUTION,
                'amount' => $amount,
                'balance_before' => $balanceBefore,
                'balance_after' => (float) $locked->amount,
                'description' => $description ?? 'Aporte por venta de cartón',
                'metadata' => $metadata,
            ]);
        });
    }

    /**
     * Entrega (parte de) el pozo a un ganador. Idempotente por $idempotencyKey:
     * repetir la misma clave no vuelve a descontar. Pensado para llamarse dentro
     * de la transacción que registra el premio, de modo que descuento y premio
     * se confirman o se revierten juntos.
     *
     * $shareCount reparte el pozo en partes iguales (cartones que completaron con
     * la misma ficha). Todas las partes calculan sobre el saldo previo a la
     * PRIMERA entrega de la ronda ($roundKey), para que ninguna se lleve menos
     * por haber reclamado después.
     *
     * @return float monto entregado en USD (0 si no hay pozo o ya estaba entregado)
     */
    public function award(
        string $jackpotTypeId,
        string $idempotencyKey,
        string $roundKey,
        int $shareCount = 1,
        ?string $roomId = null,
        ?string $description = null,
        ?array $metadata = null,
    ) : float {
        if (JackpotMovement::where('idempotency_key', $idempotencyKey)->exists()) {
            return 0.0;
        }

        $jackpot = $this->jackpots->firstOrCreateByType($jackpotTypeId);

        return DB::transaction(function() use ($jackpot, $idempotencyKey, $roundKey, $shareCount, $roomId, $description, $metadata) {
            $locked = Jackpot::where('id', $jackpot->id)->lockForUpdate()->firstOrFail();
            $balanceBefore = (float) $locked->amount;

            // Saldo del que se reparte: el previo a la primera entrega de esta ronda.
            $first = JackpotMovement::where('jackpot_id', (string) $locked->id)
                ->where('type', JackpotMovement::TYPE_AWARD)
                ->where('idempotency_key', 'like', $roundKey . ':%')
                ->orderBy('id')
                ->first();
            $pot = $first ? (float) $first->balance_before : $balanceBefore;

            $share = min(floor(($pot * 100) / max(1, $shareCount)) / 100, $balanceBefore);
            if ($share <= 0) {
                return 0.0;
            }

            $locked->decrement('amount', $share);

            $this->movements->record([
                'jackpot_id' => (string) $locked->id,
                'room_id' => $roomId,
                'type' => JackpotMovement::TYPE_AWARD,
                'amount' => $share,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceBefore - $share,
                'description' => $description ?? 'Jackpot entregado a ganador',
                'idempotency_key' => $idempotencyKey,
                'metadata' => $metadata,
            ]);

            return $share;
        });
    }

    /**
     * Revierte el aporte de una venta que luego se reembolsó (sala cancelada o
     * pago rechazado — ver BingoLotSaleReversalService). Sin esto el pozo se
     * quedaba con un aporte de dinero que el jugador recuperó al 100%.
     *
     * Idempotente por $idempotencyKey (el job de reembolso puede reintentarse).
     * Si el pozo ya no alcanza (se pagó), revierte lo que haya y devuelve el
     * faltante para que el caller lo registre en conciliación — nunca deja el
     * pozo en negativo.
     *
     * @return float faltante no revertido (0 si se revirtió completo o ya estaba revertido)
     */
    public function reverseContribution(
        string $jackpotTypeId,
        float $amount,
        string $idempotencyKey,
        ?string $roomId = null,
        ?string $description = null,
    ) : float {
        if ($amount <= 0) {
            return 0.0;
        }
        if (JackpotMovement::where('idempotency_key', $idempotencyKey)->exists()) {
            return 0.0;
        }

        $jackpot = $this->jackpots->firstOrCreateByType($jackpotTypeId);

        return DB::transaction(function() use ($jackpot, $amount, $idempotencyKey, $roomId, $description) {
            $locked = Jackpot::where('id', $jackpot->id)->lockForUpdate()->firstOrFail();
            $balanceBefore = (float) $locked->amount;
            $reversible = min($amount, $balanceBefore);

            if ($reversible < $amount) {
                Log::error('[JackpotLedgerService] reverseContribution(): el pozo no alcanza para revertir el aporte completo — conciliar manualmente', [
                    'jackpot_id' => (string) $locked->id, 'amount' => $amount, 'balance' => $balanceBefore, 'idempotency_key' => $idempotencyKey,
                ]);
            }

            $locked->decrement('amount', $reversible);

            $this->movements->record([
                'jackpot_id' => (string) $locked->id,
                'room_id' => $roomId,
                'type' => JackpotMovement::TYPE_REVERSAL,
                'amount' => $reversible,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceBefore - $reversible,
                'description' => $description ?? 'Reversión de aporte por reembolso',
                'idempotency_key' => $idempotencyKey,
                'metadata' => $reversible < $amount ? ['shortfall' => round($amount - $reversible, 4)] : null,
            ]);

            return round($amount - $reversible, 4);
        });
    }
}
