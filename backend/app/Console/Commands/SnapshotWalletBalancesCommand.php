<?php

namespace App\Console\Commands;

use App\Models\WalletDailySnapshot;
use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class SnapshotWalletBalancesCommand extends Command
{
    protected $description = 'Guarda la foto diaria de saldos de billeteras por moneda (pasivo con jugadores)';
    protected $signature = 'wallet:snapshot-balances {--date= : Fecha de la foto (por defecto hoy)}';

    public function handle() : void
    {
        $status = 'SUCCESS';

        try {
            $date = $this->option('date') ?: now()->toDateString();
            $rows = $this->snapshot($date);
            $output = "Foto de saldos {$date}: {$rows} moneda(s).";
            $this->info($output);
        } catch (Throwable $e) {
            $status = 'ERROR';
            $output = sprintf('Error al ejecutar la tarea: %s en archivo %s línea %d', $e->getMessage(), $e->getFile(), $e->getLine());
            $this->error($output);
        }

        try {
            app(CommandService::class)->logCommandExecution($this->signature, $output, $status);
        } catch (Throwable $logEx) {
            $this->error('No se pudo registrar la ejecución del comando: ' . $logEx->getMessage());
        }
    }

    /** Idempotente: repetir el mismo día reemplaza la foto. */
    public function snapshot(string $date) : int
    {
        $held = DB::table('wallet_holds as h')->join('wallets as w', 'w.id', '=', 'h.wallet_id')
            ->where('h.status', 'HELD')->groupBy('w.currency_id')
            ->pluck(DB::raw('SUM(h.amount)'), 'w.currency_id');

        $rows = DB::table('wallets')->groupBy('currency_id')->get([
            'currency_id',
            DB::raw('COUNT(*) as wallets'),
            DB::raw('SUM(balance > 0) as with_balance'),
            DB::raw('COALESCE(SUM(balance), 0) as balance'),
            DB::raw('COALESCE(SUM(bonus_balance), 0) as bonus'),
            DB::raw('COALESCE(SUM(pending_debt), 0) as debt'),
        ]);

        foreach ($rows as $r) {
            WalletDailySnapshot::updateOrCreate(
                ['snapshot_date' => $date, 'currency_id' => $r->currency_id],
                [
                    'wallets_count' => (int) $r->wallets,
                    'wallets_with_balance' => (int) $r->with_balance,
                    'total_balance' => round((float) $r->balance, 2),
                    'total_bonus' => round((float) $r->bonus, 2),
                    'total_pending_debt' => round((float) $r->debt, 2),
                    'total_held' => round((float) ($held[$r->currency_id] ?? 0), 2),
                ],
            );
        }

        return $rows->count();
    }
}
