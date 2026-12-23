<?php

namespace App\Console\Commands;

use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class RollupNotificationStatsCommand extends Command
{
    protected $description = 'Resume por día y tipo cuántas notificaciones se enviaron y se leyeron (antes de que se purguen)';
    protected $signature = 'notifications:rollup-stats {--days=8 : Cuántos días hacia atrás recalcular (captura lecturas tardías)}';

    public function handle() : void
    {
        $status = 'SUCCESS';

        try {
            $rows = $this->rollup(max(1, (int) $this->option('days')));
            $output = "Resumen de notificaciones recalculado: {$rows} fila(s).";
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

    /** Idempotente: reemplaza los totales de cada día/tipo recalculado. */
    public function rollup(int $days) : int
    {
        $since = now()->subDays($days)->toDateString();

        return DB::affectingStatement("
            INSERT INTO notification_daily_stats (stat_date, type, sent, read_count, read_minutes_sum, telegram_sent, telegram_failed, telegram_blocked, created_at, updated_at)
            SELECT DATE(created_at), type, COUNT(*), COALESCE(SUM(is_read = 1), 0),
                COALESCE(SUM(CASE WHEN is_read = 1 AND read_at IS NOT NULL THEN GREATEST(TIMESTAMPDIFF(MINUTE, created_at, read_at), 0) END), 0),
                COALESCE(SUM(telegram_status = 'sent'), 0), COALESCE(SUM(telegram_status = 'failed'), 0), COALESCE(SUM(telegram_status = 'blocked'), 0), NOW(), NOW()
            FROM notifications WHERE DATE(created_at) >= ? GROUP BY DATE(created_at), type
            ON DUPLICATE KEY UPDATE sent = VALUES(sent), read_count = VALUES(read_count),
                read_minutes_sum = VALUES(read_minutes_sum), telegram_sent = VALUES(telegram_sent),
                telegram_failed = VALUES(telegram_failed), telegram_blocked = VALUES(telegram_blocked), updated_at = NOW()
        ", [$since]);
    }
}
