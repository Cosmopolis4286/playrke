<?php

namespace App\Console\Commands;

use App\Models\ExportLog;
use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Mantenimiento de exportaciones: borra los archivos generados en cola que caducaron (o quedaron huérfanos), marca como
 * fallidas las que se quedaron en cola/ejecución más de un día y poda el registro pasado el periodo de retención.
 */
class ExportsPruneCommand extends Command
{
    protected $description = 'Borra archivos de exportación caducados y poda el registro de exportaciones';
    protected $signature = 'exports:prune';

    public function handle() : int
    {
        $status = 'SUCCESS';

        try {
            $files = $this->pruneFiles();
            $stuck = ExportLog::whereIn('status', [ExportLog::STATUS_QUEUED, ExportLog::STATUS_RUNNING])
                ->where('created_at', '<', now()->subDay())
                ->update(['status' => ExportLog::STATUS_FAILED, 'error' => 'No terminó (cola detenida o proceso interrumpido)', 'payload' => null, 'finished_at' => now()]);
            $logs = ExportLog::where('created_at', '<', now()->subDays((int) config('exports.log_days', 365)))->delete();

            $output = "Exportaciones: {$files} archivos borrados, {$stuck} pendientes marcadas como fallidas, {$logs} registros purgados.";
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

    private function pruneFiles() : int
    {
        $disk = Storage::disk('local');
        $cutoff = now()->subHours((int) config('exports.files_hours', 48))->getTimestamp();
        $deleted = 0;

        // Registros con enlace caducado.
        foreach (ExportLog::whereNotNull('file_path')->where('expires_at', '<', now())->get() as $log) {
            if ($disk->exists($log->file_path)) {
                $disk->delete($log->file_path);
                $deleted++;
            }
            $log->update(['file_path' => null]);
        }

        // Archivos sin registro (o muy viejos).
        foreach ($disk->files('exports') as $file) {
            if ($disk->lastModified($file) < $cutoff) {
                $disk->delete($file);
                $deleted++;
            }
        }

        return $deleted;
    }
}
