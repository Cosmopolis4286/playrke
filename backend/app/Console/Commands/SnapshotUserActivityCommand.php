<?php

namespace App\Console\Commands;

use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class SnapshotUserActivityCommand extends Command
{
    /** Movimientos que inicia el propio jugador (cuentan como actividad). */
    public const PLAYER_TYPES = ['PURCHASE', 'TRIVIA_ENTRY', 'DEPOSIT', 'WITHDRAWAL', 'MARKETPLACE_PURCHASE', 'CRYPTO_DEPOSIT', 'CRYPTO_WITHDRAWAL'];

    protected $description = 'Registra los días de actividad de los jugadores (compras, depósitos, retiros, juego) para retención y cohortes';
    protected $signature = 'metrics:snapshot-user-activity {--date= : Día a registrar (por defecto ayer)}';

    public function handle() : void
    {
        $status = 'SUCCESS';

        try {
            $date = $this->option('date') ?: now()->subDay()->toDateString();
            $rows = $this->snapshot($date);
            $output = "Actividad {$date}: {$rows} jugador(es).";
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

    /** Idempotente (INSERT IGNORE sobre la clave user_id + día). */
    public function snapshot(string $date) : int
    {
        $placeholders = implode(',', array_fill(0, count(self::PLAYER_TYPES), '?'));

        return DB::affectingStatement("
            INSERT IGNORE INTO user_activity_days (user_id, activity_date)
            SELECT DISTINCT user_id, DATE(created_at) FROM wallet_movements
            WHERE DATE(created_at) = ? AND type IN ({$placeholders}) AND status IN ('COMPLETED', 'PENDING') AND user_id IS NOT NULL
        ", [$date, ...self::PLAYER_TYPES]);
    }
}
