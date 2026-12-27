<?php

namespace App\Console\Commands;

use App\Models\Notification;
use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Purga notificaciones in-app viejas — antes de este comando, a diferencia
 * de audits/logs (que sí tienen audit:prune/logs:prune), la tabla
 * notifications crecía sin límite. Solo purga notificaciones ya leídas: una
 * no leída con más de RETENTION_DAYS se conserva hasta que el usuario la
 * vea, en vez de desaparecer un aviso que nunca llegó a notarse.
 */
class NotificationPruneCommand extends Command
{
    /** Mismo tamaño de lote que AuditPruneCommand — evita un DELETE masivo bloqueante. */
    private const CHUNK_SIZE = 1000;

    protected $description = 'Purga notificaciones in-app leídas y no leídas antiguas (config/notifications.php)';
    protected $signature = 'notifications:prune';

    public function handle() : void
    {
        $status = 'SUCCESS';

        try {
            $readDays = (int) config('notifications.prune.read_days', 90);
            $unreadDays = (int) config('notifications.prune.unread_days', 180);
            $deleted = $this->purge(true, $readDays) + $this->purge(false, $unreadDays);

            $output = "Se purgaron {$deleted} notificaciones (leídas > {$readDays} días, no leídas > {$unreadDays} días).";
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

    private function purge(bool $read, int $days) : int
    {
        if ($days <= 0) {
            return 0;
        }

        $deleted = 0;
        Notification::where('is_read', $read)->where('created_at', '<', now()->subDays($days))
            ->chunkById(self::CHUNK_SIZE, function($notifications) use (&$deleted) {
                $ids = $notifications->pluck('id');
                Notification::whereIn('id', $ids)->delete();
                $deleted += $ids->count();
            });

        return $deleted;
    }
}
