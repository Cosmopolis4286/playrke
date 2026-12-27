<?php

namespace App\Console\Commands;

use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Purga sesiones caducadas (driver "database") en lotes. Antes lo hacía la lotería de Laravel (2 % de las peticiones):
 * si las sesiones se acumulaban, esa petición borraba todas de golpe (964 000 filas ≈ 8 s). Con este comando horario el
 * trabajo es pequeño y previsible, y la lotería queda desactivada para el driver database (config/session.php).
 */
class SessionsPruneCommand extends Command
{
    private const CHUNK_SIZE = 5000;

    protected $description = 'Borra en lotes las sesiones caducadas (más antiguas que SESSION_LIFETIME)';
    protected $signature = 'sessions:prune';

    public function handle() : void
    {
        $status = 'SUCCESS';

        try {
            if (config('session.driver') !== 'database') {
                $output = 'El driver de sesión no es "database": nada que purgar.';
            } else {
                $cutoff = now()->subMinutes((int) config('session.lifetime', 120))->getTimestamp();
                $table = config('session.table', 'sessions');
                $deleted = 0;

                do {
                    $batch = DB::table($table)->where('last_activity', '<=', $cutoff)->limit(self::CHUNK_SIZE)->delete();
                    $deleted += $batch;
                } while ($batch === self::CHUNK_SIZE);

                $output = "Se purgaron {$deleted} sesiones caducadas.";
            }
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

        if ($status === 'SUCCESS') {
            $this->info($output);
        }
    }
}
