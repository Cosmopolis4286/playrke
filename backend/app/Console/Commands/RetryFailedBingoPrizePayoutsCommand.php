<?php

namespace App\Console\Commands;

use App\Domains\Games\Bingo\Models\Card\CardPrize\BingoCardPrize;
use App\Domains\Games\Bingo\Services\Winner\BingoPrizePayoutService;
use App\Domains\Games\Common\Services\PrizePayoutRetryPolicy;
use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class RetryFailedBingoPrizePayoutsCommand extends Command
{
    protected $description = 'Reintenta acreditar a la wallet los premios de bingo cuyo pago automático falló';
    protected $signature = 'bingo:retry-failed-prize-payouts';

    public function handle(BingoPrizePayoutService $payoutService) : void
    {
        $status = 'SUCCESS';
        $retried = 0;
        $skipped = 0;
        $exhausted = 0;

        try {
            // La fuente de verdad son los pagos fallidos. Agrupar desde pagos
            // evita recorrer premios y comparar BIGINT en PHP registro a registro.
            $exhaustedPrizeIds = DB::table('bingo_card_prize_payments as payments')
                ->join('bingo_card_prizes as prizes', 'prizes.id', '=', 'payments.card_prize_id')
                ->whereIn('prizes.prize_status', ['waiting', 'processing'])
                ->whereNull('prizes.deleted_at')
                ->where('payments.payment_status', 'failed')
                ->whereNull('payments.deleted_at')
                ->select('payments.card_prize_id')
                ->groupBy('payments.card_prize_id')
                ->havingRaw('COUNT(*) >= ?', [PrizePayoutRetryPolicy::MAX_ATTEMPTS])
                ->pluck('payments.card_prize_id')
                ->map(fn ($id) => (string) $id)
                ->all();

            $exhausted = count($exhaustedPrizeIds);
            if ($exhausted > 0) {
                Log::warning('[Bingo:RetryPrizePayouts] Premios agotaron el máximo de intentos y requieren revisión manual', [
                    'count' => $exhausted,
                    'max_attempts' => PrizePayoutRetryPolicy::MAX_ATTEMPTS,
                ]);

                // Un premio que agotó los reintentos no puede quedarse solo en el
                // log: el ganador no cobra hasta que alguien lo resuelva. La alerta
                // es idempotente por premio, así que no se duplica cada 5 minutos.
                BingoCardPrize::whereIn('id', $exhaustedPrizeIds)->get()->each(
                    fn (BingoCardPrize $prize) => app(\App\Services\Platform\FinancialReconciliationService::class)->record(
                        type: \App\Models\Platform\FinancialReconciliationItem::TYPE_BINGO_PRIZE_PAYOUT_EXHAUSTED,
                        message: "El premio #{$prize->id} de la sala #{$prize->room_id} agotó los reintentos de pago: acreditarlo o resolverlo a mano.",
                        amount: (float) $prize->local_amount,
                        currencyId: $prize->currency_id ? (string) $prize->currency_id : null,
                        roomId: (string) $prize->room_id,
                        idempotencyKey: "bingo-prize-payout-exhausted-{$prize->id}",
                        details: ['card_prize_id' => (string) $prize->id, 'prize_status' => $prize->prize_status],
                    ),
                );
            }

            // 'processing' incluido: payout() reconoce estados intermedios y
            // protege la acreditación para evitar duplicados.
            BingoCardPrize::whereIn('prize_status', ['waiting', 'processing'])
                ->when($exhaustedPrizeIds !== [], fn ($query) => $query->whereNotIn('id', $exhaustedPrizeIds))
                ->chunkById(50, function($chunk) use ($payoutService, &$retried, &$skipped) {
                    // Intentos fallidos y último fallo de TODO el lote en una consulta (antes: 2 por premio).
                    $failures = DB::table('bingo_card_prize_payments')
                        ->whereIn('card_prize_id', $chunk->pluck('id'))
                        ->where('payment_status', 'failed')
                        ->whereNull('deleted_at')
                        ->groupBy('card_prize_id')
                        ->selectRaw('card_prize_id, COUNT(*) as attempts, MAX(created_at) as last_at')
                        ->get()
                        ->keyBy(fn ($row) => (string) $row->card_prize_id);

                    foreach ($chunk as $cardPrize) {
                        $failure = $failures->get((string) $cardPrize->id);
                        $attempts = (int) ($failure->attempts ?? 0);
                        $lastAt = $failure?->last_at ? \Illuminate\Support\Carbon::parse($failure->last_at) : null;

                        if (! PrizePayoutRetryPolicy::isReadyToRetry($lastAt, $attempts)) {
                            $skipped++;

                            continue;
                        }

                        try {
                            $payoutService->payout($cardPrize);
                            $cardPrize->refresh();

                            if ($cardPrize->isClaimed()) {
                                $retried++;
                                $this->info("Premio #{$cardPrize->id} acreditado exitosamente.");
                            } else {
                                $skipped++;
                            }
                        } catch (Throwable $e) {
                            $skipped++;
                            Log::error('[Bingo:RetryPrizePayouts] Error al reintentar un premio', [
                                'card_prize_id' => (string) $cardPrize->id,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                });

            $output = "Revisión completada. Premios acreditados: {$retried}. Aún pendientes: {$skipped}. Requieren revisión manual por agotar intentos: {$exhausted}.";
        } catch (Throwable $e) {
            $status = 'ERROR';
            $output = sprintf(
                'Error al ejecutar la tarea: %s en archivo %s línea %d',
                $e->getMessage(),
                $e->getFile(),
                $e->getLine(),
            );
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
}
