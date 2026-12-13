<?php

namespace App\Console\Commands;

use App\Domains\Games\Bingo\Models\Card\BingoCardLot;
use App\Domains\Games\Bingo\Services\Payment\BingoPendingPaymentStartService;
use App\Models\Platform\FinancialReconciliationItem;
use App\Services\Commands\CommandService;
use App\Services\Platform\FinancialReconciliationService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Controles periódicos de la red comercial de Bingo:
 *  1. Escala a conciliación (y avisa a la comercializadora) los pagos de
 *     compradores externos que llevan más de bingo.stale_payment_hours PENDING.
 *  2. Revisa que las comisiones de red guardadas en cada lote reciente
 *     (vendedor + agencia + comercializadora) sean coherentes con su venta:
 *     ninguna negativa y su suma nunca mayor que el importe vendido.
 *
 * Idempotente: cada hallazgo se registra una sola vez (clave por pago/lote).
 */
class BingoAuditNetworkCommand extends Command
{
    protected $description = 'Escala pagos de bingo sin revisar y audita la coherencia de las comisiones de red';
    protected $signature = 'bingo:audit-network';

    public function handle(BingoPendingPaymentStartService $payments, FinancialReconciliationService $reconciliation) : void
    {
        $status = 'SUCCESS';

        try {
            $stale = $payments->escalateStale((int) config('bingo.stale_payment_hours', 6));
            $mismatches = $this->auditCommissions($reconciliation);
            $output = "Completado. Pagos escalados: {$stale}. Lotes con comisión incoherente: {$mismatches}.";
        } catch (Throwable $e) {
            $status = 'ERROR';
            $output = sprintf('Error general: %s en %s:%d', $e->getMessage(), $e->getFile(), $e->getLine());
            $this->error($output);
        }

        try {
            app(CommandService::class)->logCommandExecution($this->signature, $output, $status);
        } catch (Throwable $logEx) {
            $this->error('No se pudo registrar la ejecución del comando: ' . $logEx->getMessage());
        }

        if ($status === 'SUCCESS') {
            $this->info($output);
        }
    }

    private function auditCommissions(FinancialReconciliationService $reconciliation) : int
    {
        $found = 0;

        BingoCardLot::query()
            ->where('created_at', '>=', now()->subDays(2))
            ->where('sale_amount', '>', 0)
            ->where(fn ($q) => $q
                ->whereRaw('commission_amount < 0 OR subsidiary_commission_amount < 0 OR commerce_commission_amount < 0')
                ->orWhereRaw('(COALESCE(commission_amount, 0) + subsidiary_commission_amount + commerce_commission_amount) > sale_amount'))
            ->orderBy('id')
            ->chunkById(100, function($lots) use (&$found, $reconciliation) {
                foreach ($lots as $lot) {
                    $reconciliation->record(
                        type: FinancialReconciliationItem::TYPE_BINGO_COMMISSION_MISMATCH,
                        message: "La comisión de red del lote #{$lot->id} no es coherente con su venta de {$lot->sale_amount}.",
                        amount: (float) $lot->sale_amount,
                        currencyId: $lot->currency_id ? (string) $lot->currency_id : null,
                        roomId: (string) $lot->room_id,
                        lotId: (string) $lot->id,
                        idempotencyKey: "bingo-commission-mismatch-{$lot->id}",
                        details: [
                            'seller' => (float) $lot->commission_amount,
                            'subsidiary' => (float) $lot->subsidiary_commission_amount,
                            'commerce' => (float) $lot->commerce_commission_amount,
                        ],
                    );
                    $found++;
                }
            });

        return $found;
    }
}
