<?php

namespace App\Console\Commands;

use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Mantenimiento de entregas: poda delivery_logs, failed_jobs y los CSV del resumen semanal, y avisa (log crítico,
 * visible en /logs y en la alerta de errores) si hay demasiados jobs fallidos o el correo está mal configurado.
 */
class DeliveryPruneCommand extends Command
{
    private const CHUNK_SIZE = 5000;

    protected $description = 'Poda el registro de entregas, los jobs fallidos y los CSV de reportes; avisa de fallos de correo';
    protected $signature = 'delivery:prune';

    public function handle() : int
    {
        $status = 'SUCCESS';

        try {
            $logs = $this->prune('delivery_logs', 'created_at', (int) config('delivery.log_days', 90));
            $failedPruned = $this->prune('failed_jobs', 'failed_at', (int) config('delivery.failed_jobs_days', 14));
            $files = $this->pruneReports((int) config('delivery.reports_days', 30));
            $failedNow = (int) DB::table('failed_jobs')->count();
            $warnings = $this->configurationWarnings();

            if ($failedNow > (int) config('delivery.failed_jobs_alert', 20)) {
                Log::critical("[delivery:prune] Hay {$failedNow} jobs fallidos en la cola (umbral " . config('delivery.failed_jobs_alert') . '). Revisar failed_jobs.');
            }
            foreach ($warnings as $warning) {
                Log::critical('[delivery:prune] ' . $warning);
            }

            $output = "Entregas: {$logs} registros, {$failedPruned} jobs fallidos y {$files} CSV purgados; {$failedNow} jobs fallidos pendientes; " . count($warnings) . ' avisos de configuración.';
        } catch (Throwable $e) {
            $status = 'ERROR';
            $output = sprintf('Error al ejecutar la tarea: %s en archivo %s línea %d', $e->getMessage(), $e->getFile(), $e->getLine());
        }

        try {
            app(CommandService::class)->logCommandExecution($this->signature, $output, $status);
        } catch (Throwable $logEx) {
            $this->error('No se pudo registrar la ejecución del comando: ' . $logEx->getMessage());
        }

        $status === 'SUCCESS' ? $this->info($output) : $this->error($output);

        return $status === 'SUCCESS' ? self::SUCCESS : self::FAILURE;
    }

    /** @return list<string> problemas de configuración del correo que no deben pasar desapercibidos en producción */
    public static function configurationWarnings() : array
    {
        $warnings = [];
        if (app()->isProduction()) {
            if (in_array(config('mail.default'), ['log', 'array'], true)) {
                $warnings[] = 'MAIL_MAILER=' . config('mail.default') . ' en producción: los correos NO se envían (solo se escriben en el log).';
            }
            if (str_ends_with((string) config('mail.from.address'), '@example.com')) {
                $warnings[] = 'MAIL_FROM_ADDRESS sigue con el valor de ejemplo (' . config('mail.from.address') . ').';
            }
        }

        return $warnings;
    }

    private function prune(string $table, string $column, int $days) : int
    {
        if ($days <= 0) {
            return 0;
        }

        $cutoff = now()->subDays($days);
        $deleted = 0;
        do {
            $batch = DB::table($table)->where($column, '<', $cutoff)->limit(self::CHUNK_SIZE)->delete();
            $deleted += $batch;
        } while ($batch === self::CHUNK_SIZE);

        return $deleted;
    }

    private function pruneReports(int $days) : int
    {
        if ($days <= 0) {
            return 0;
        }

        $disk = Storage::disk('local');
        $cutoff = now()->subDays($days)->getTimestamp();
        $deleted = 0;
        foreach ($disk->files('reports') as $file) {
            if ($disk->lastModified($file) < $cutoff) {
                $disk->delete($file);
                $deleted++;
            }
        }

        return $deleted;
    }
}
