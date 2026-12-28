<?php

namespace App\Console\Commands;

use App\Models\XpTransaction;
use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Throwable;

/** Purga el historial de XP más antiguo que levels.history_days (config/levels.php). */
class XpPruneCommand extends Command
{
    private const CHUNK_SIZE = 5000;

    protected $description = 'Purga el historial de XP (xp_transactions) más antiguo que levels.history_days';
    protected $signature = 'xp:prune';

    public function handle() : int
    {
        $status = 'SUCCESS';

        try {
            $days = (int) config('levels.history_days', 365);
            $deleted = 0;

            if ($days > 0) {
                $cutoff = now()->subDays($days);
                do {
                    $batch = XpTransaction::where('created_at', '<', $cutoff)->limit(self::CHUNK_SIZE)->delete();
                    $deleted += $batch;
                } while ($batch === self::CHUNK_SIZE);
            }

            $output = "Se purgaron {$deleted} movimientos de XP (más de {$days} días).";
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
}
