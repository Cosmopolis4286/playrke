<?php

namespace App\Console\Commands;

use App\Models\UserDailyMissionProgress;
use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Purga el progreso diario de misiones antiguo (config/missions.php, prune_days): la tabla crecía sin límite
 * (~2 filas por jugador y día).
 */
class MissionsPruneCommand extends Command
{
    private const CHUNK_SIZE = 5000;

    protected $description = 'Purga el progreso diario de misiones más antiguo que missions.prune_days';
    protected $signature = 'missions:prune';

    public function handle() : int
    {
        $status = 'SUCCESS';

        try {
            $days = (int) config('missions.prune_days', 180);
            $deleted = 0;

            if ($days > 0) {
                $cutoff = now()->subDays($days)->toDateString();
                do {
                    $batch = UserDailyMissionProgress::where('date', '<', $cutoff)->limit(self::CHUNK_SIZE)->delete();
                    $deleted += $batch;
                } while ($batch === self::CHUNK_SIZE);
            }

            $output = "Se purgaron {$deleted} filas de progreso de misiones (más de {$days} días).";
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
