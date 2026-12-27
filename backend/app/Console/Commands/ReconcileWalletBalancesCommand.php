<?php

namespace App\Console\Commands;

use App\Domains\Wallet\Services\WalletBalanceReconciliationService;
use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class ReconcileWalletBalancesCommand extends Command
{
    /** Ventana de la revisión incremental: más que el intervalo de 15 min, para no perder nada si una ejecución se salta. */
    private const WINDOW_MINUTES = 60;
    protected $description = 'Alerta wallets cuyo balance no coincide con el balance_after de su último movimiento (drift entre balance y el ledger)';
    protected $signature = 'wallet:reconcile-balances {--full : Revisar todas las wallets (por defecto, solo las que se movieron en la última hora)}';

    public function handle(WalletBalanceReconciliationService $service) : void
    {
        $status = 'SUCCESS';

        try {
            // Cada 15 min solo se revisa lo reciente; el barrido completo (todas las wallets) corre una vez al día o con --full.
            $full = (bool) $this->option('full') || Cache::add('wallet:reconcile:last-full', 1, now()->addDay());
            $count = $service->reconcileAndAlert($full ? null : now()->subMinutes(self::WINDOW_MINUTES));
            $output = $count === 0
                ? 'Sin drift detectado entre wallets.balance y el ledger.'
                : "Se detectaron {$count} wallet(s) con drift de balance — ver logs/notificación para detalle.";

            if ($count > 0) {
                $this->warn($output);
            }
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

        if ($status === 'SUCCESS' && (! isset($count) || $count === 0)) {
            $this->info($output);
        }
    }
}
