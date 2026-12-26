<?php

namespace App\Domains\Games\Bingo\Services\Room\Metrics;

use App\Domains\Games\Bingo\Models\Card\BingoCardLot;
use App\Domains\Games\Bingo\Models\Creator\BingoCreatorSale;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Models\Platform\FinancialReconciliationItem;
use App\Services\Jackpot\JackpotLedgerService;
use App\Services\Platform\FinancialReconciliationService;
use App\Services\Platform\PlatformReceivableService;
use App\Services\Platform\PlatformWalletService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Revierte lo que la venta de un lote sumó cuando ese lote se reembolsa
 * (sala cancelada — manual o por mínimo no alcanzado — o pago rechazado).
 *
 * Antes el reembolso devolvía el 100% al jugador pero nada más se tocaba:
 *  - la plataforma se quedaba con la comisión RKE ya acreditada,
 *  - el jackpot se quedaba con el aporte,
 *  - la sala seguía contando esa venta en total_sales/total_cards/comisiones y,
 *    peor, en su prize_pool: en un pago rechazado (la sala sigue activa) los
 *    ganadores cobraban un bote inflado con dinero ya devuelto.
 *
 * Revierte exactamente lo registrado en bingo_card_lots.financial_breakdown al
 * vender (ver RoomMetricsService) — no recalcula con los % actuales de la sala,
 * que pueden haber cambiado después. Lotes previos sin desglose: no se pueden
 * revertir con exactitud → se loguea para conciliación manual.
 *
 * Debe llamarse dentro de la transacción del reembolso (BingoCardLotRefundJob),
 * que ya garantiza una sola ejecución por lote (lote ACTIVE → REFUNDED bajo
 * lock); las reversas de wallet/jackpot además son idempotentes por lote.
 */
final class BingoLotSaleReversalService
{
    public function __construct(
        private readonly PlatformWalletService $platformWallet,
        private readonly JackpotLedgerService $jackpotLedger,
        private readonly PlatformReceivableService $receivables,
        private readonly FinancialReconciliationService $reconciliation,
    ) {
    }

    /**
     * @return array{reversed: bool, channel: string|null, refund_to_seller: float}
     *                                                                              reversed:         false si el lote no tiene desglose (venta previa al registro).
     *                                                                              channel:          'wallet' | 'offline' | null (sin desglose).
     *                                                                              refund_to_seller: en venta fuera del sistema, lo que la plataforma ya le
     *                                                                              había cobrado al comercio y le devuelve para que reembolse
     *                                                                              al comprador (el resto del dinero ya lo tiene en efectivo).
     */
    public function reverse(BingoCardLot $lot, BingoRoom $room) : array
    {
        $this->reversePlayerSpend($lot);

        $b = $lot->financial_breakdown;
        if (! is_array($b) || ($b['version'] ?? null) !== 1) {
            Log::warning('[BingoLotSaleReversalService] Lote sin desglose financiero — no se revierten métricas, RKE ni jackpot; conciliar manualmente', [
                'lot_id' => (string) $lot->id, 'room_id' => (string) $room->id,
            ]);
            $this->reconciliation->record(
                type: FinancialReconciliationItem::TYPE_LEGACY_LOT_NOT_REVERSED,
                message: "Lote reembolsado sin desglose (venta previa al registro): métricas, RKE y jackpot de la sala #{$room->uuid_code} no se revirtieron.",
                amount: (float) $lot->sale_amount,
                currencyId: $lot->currency_id ? (string) $lot->currency_id : null,
                roomId: (string) $room->id,
                lotId: (string) $lot->id,
                idempotencyKey: "legacy-lot-not-reversed-{$lot->id}",
            );

            return ['reversed' => false, 'channel' => null, 'refund_to_seller' => 0.0];
        }

        $this->reverseRoomMetrics($room, $b);
        $this->reverseCreatorSale($room, $b);

        $currencyId = ! empty($b['currency_id']) ? (string) $b['currency_id'] : null;
        $channel = ($b['channel'] ?? 'wallet') === 'offline' ? 'offline' : 'wallet';
        $refundToSeller = 0.0;

        if ($channel === 'wallet') {
            // Venta con billetera: devolver el RKE que se acreditó al vender.
            $this->reversePlatformAmount('rke', $currencyId, (float) ($b['rke_credited_local'] ?? 0), $lot, $room);
        } else {
            // Venta fuera del sistema: si la deuda seguía pendiente, se anula y
            // listo (el comercio tiene todo el dinero y se lo devuelve al
            // comprador). Si ya la había pagado, la plataforma le devuelve lo
            // cobrado — RKE y fondeo de bote/jackpot — para que pueda reembolsar.
            $settled = $this->receivables->cancelForLot((string) $lot->id);
            if ($settled) {
                $refundToSeller += $this->reversePlatformAmount('rke', $currencyId, (float) $settled->rke_amount, $lot, $room);
                $refundToSeller += $this->reversePlatformAmount(
                    'pool',
                    $currencyId,
                    (float) $settled->jackpot_amount + (float) $settled->prize_pool_amount,
                    $lot,
                    $room,
                );
            }
        }

        if (! empty($b['jackpot_type_id']) && (float) ($b['jackpot_credited_usd'] ?? 0) > 0) {
            $shortfall = $this->jackpotLedger->reverseContribution(
                jackpotTypeId: (string) $b['jackpot_type_id'],
                amount: (float) $b['jackpot_credited_usd'],
                idempotencyKey: "bingo-lot-jackpot-reversal-{$lot->id}",
                roomId: (string) $room->id,
                description: "Reversión aporte jackpot – Sala #{$room->uuid_code} (lote reembolsado)",
            );
            if ($shortfall > 0) {
                $this->reconciliation->record(
                    type: FinancialReconciliationItem::TYPE_JACKPOT_REVERSAL_SHORTFALL,
                    message: "El pozo del jackpot no alcanzaba para devolver el aporte de un lote reembolsado (sala #{$room->uuid_code}). Faltante en USD.",
                    amount: $shortfall,
                    roomId: (string) $room->id,
                    lotId: (string) $lot->id,
                    idempotencyKey: "jackpot-reversal-shortfall-{$lot->id}",
                    details: ['jackpot_type_id' => (string) $b['jackpot_type_id'], 'currency' => 'USD'],
                );
            }
        }

        // La reversión ocurre antes de marcar el lote REFUNDED. Recalcular
        // excluyendo este lote evita depender de deltas y repara también drift
        // acumulado cuando todos los lotes activos tienen desglose financiero.
        app(\App\Domains\Games\Bingo\Services\Room\Metrics\BingoRoomMetricsSynchronizer::class)
            ->synchronize($room, (string) $lot->id);

        return ['reversed' => true, 'channel' => $channel, 'refund_to_seller' => round($refundToSeller, 2)];
    }

    private function reverseCreatorSale(BingoRoom $room, array $b) : void
    {
        $cs = $b['creator_sale'] ?? null;
        $currencyId = $b['currency_id'] ?? null;
        if (! is_array($cs) || ! $currencyId) {
            return;
        }

        $sale = BingoCreatorSale::where('room_id', $room->id)
            ->where('creator_user_id', $cs['creator_user_id'])
            ->where('currency_id', $currencyId)
            ->lockForUpdate()
            ->first();
        if (! $sale) {
            return;
        }

        // Genérico por clave (ver reverseRoomMetrics): creator_user_id no es monto.
        unset($cs['creator_user_id']);
        $sale->update($this->subtractAll($sale->getAttributes(), $cs));
    }

    /**
     * Saca de la wallet de plataforma lo que hay que devolver por un lote
     * reembolsado. Si no alcanza el saldo (ya se retiró), queda una alerta de
     * conciliación y devuelve 0: nunca se reintegra al comercio dinero que la
     * plataforma no pudo devolver (eso crearía dinero de la nada).
     *
     * @param 'rke'|'pool' $kind
     *
     * @return float monto efectivamente revertido
     */
    private function reversePlatformAmount(string $kind, ?string $currencyId, float $amount, BingoCardLot $lot, BingoRoom $room) : float
    {
        $amount = round($amount, 2);
        if (! $currencyId || $amount <= 0) {
            return 0.0;
        }

        $movement = $kind === 'rke'
            ? $this->platformWallet->reverseRke(
                $currencyId,
                $amount,
                "bingo-lot-rke-reversal-{$lot->id}",
                "Reversión comisión RKE – Sala #{$room->uuid_code} (lote reembolsado)",
            )
            : $this->platformWallet->reversePoolFunding(
                $currencyId,
                $amount,
                "bingo-lot-pool-reversal-{$lot->id}",
                "Devolución fondeo bote/jackpot – Sala #{$room->uuid_code} (lote reembolsado)",
            );

        if ($movement) {
            return $amount;
        }

        $this->reconciliation->record(
            type: FinancialReconciliationItem::TYPE_RKE_REVERSAL_FAILED,
            message: $kind === 'rke'
                ? "No se pudo devolver el RKE de un lote reembolsado (sala #{$room->uuid_code}): la wallet de plataforma no tiene saldo suficiente."
                : "No se pudo devolver el fondeo de bote/jackpot de un lote reembolsado (sala #{$room->uuid_code}): la wallet de plataforma no tiene saldo suficiente.",
            amount: $amount,
            currencyId: $currencyId,
            roomId: (string) $room->id,
            lotId: (string) $lot->id,
            idempotencyKey: "{$kind}-reversal-failed-{$lot->id}",
            details: ['kind' => $kind],
        );

        return 0.0;
    }

    /**
     * Resta del gasto acumulado del jugador (LTV) lo reembolsado. Solo compras
     * directas del jugador (seller_type USER); es métrica, no frena el reembolso.
     */
    private function reversePlayerSpend(BingoCardLot $lot) : void
    {
        if ($lot->seller_type !== 'USER' || ! $lot->room_user_id || (float) $lot->exchange_rate <= 0) {
            return;
        }

        try {
            $usd = round((float) $lot->sale_amount / (float) $lot->exchange_rate, 3);
            \Illuminate\Support\Facades\DB::table('bingo_room_users')->where('id', (string) $lot->room_user_id)
                ->update(['amount_spent_usd' => \Illuminate\Support\Facades\DB::raw('GREATEST(amount_spent_usd - ' . number_format($usd, 3, '.', '') . ', 0)')]);
        } catch (Throwable $e) {
            Log::warning('[BingoLotSaleReversalService] No se pudo revertir amount_spent_usd', ['lot_id' => (string) $lot->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Resta a la sala cada monto del desglose. Genérico por clave: cualquier
     * columna nueva que RoomMetricsService agregue al desglose (ej. comisiones
     * de agencia/comercializadora) se revierte sin tocar este servicio.
     * prize_pool también se descuenta de full_house_prize (se suman juntos).
     */
    private function reverseRoomMetrics(BingoRoom $room, array $b) : void
    {
        $locked = BingoRoom::where('id', $room->id)->lockForUpdate()->firstOrFail();

        $update = $this->subtractAll($locked->getAttributes(), (array) ($b['room_usd'] ?? []));

        $currencyId = $b['currency_id'] ?? null;
        $local = $b['room_local'] ?? null;
        if ($currencyId && is_array($local)) {
            $metrics = (array) ($locked->metrics_by_currency ?? []);
            $metrics[$currencyId] = array_merge(
                (array) ($metrics[$currencyId] ?? []),
                $this->subtractAll((array) ($metrics[$currencyId] ?? []), $local),
            );
            $update['metrics_by_currency'] = $metrics;
        }

        $locked->update($update);
        $room->fill($locked->only(array_keys($update)));
    }

    /**
     * @param array<string, mixed> $current Valores actuales (fila o entrada JSON)
     * @param array<string, mixed> $amounts Montos a restar
     *
     * @return array<string, int|float> Solo las claves afectadas, sin bajar de 0
     */
    private function subtractAll(array $current, array $amounts) : array
    {
        $out = [];
        foreach ($amounts as $key => $amount) {
            if (! is_numeric($amount) || (float) $amount == 0.0) {
                continue;
            }
            $out[$key] = $key === 'total_cards'
                ? max(0, (int) ($current[$key] ?? 0) - (int) $amount)
                : round(max(0, (float) ($current[$key] ?? 0) - (float) $amount), 3);
        }
        if (isset($amounts['prize_pool']) && (float) $amounts['prize_pool'] != 0.0) {
            $out['full_house_prize'] = round(max(0, (float) ($current['full_house_prize'] ?? 0) - (float) $amounts['prize_pool']), 3);
        }

        return $out;
    }
}
