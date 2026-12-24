<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Ops\Heartbeat;
use Illuminate\Console\Command;

/**
 * Healthcheck de Docker de workers y scheduler. Sale con 1 si el proceso sigue vivo pero ya no trabaja
 * (worker colgado, scheduler detenido), que es lo que un simple "el proceso existe" no detecta.
 *
 *   ops:health worker    --max-idle=120 --max-busy=900   vuelta del ciclo reciente, o trabajo en curso dentro de su tope
 *   ops:health scheduler --max-age=180                   latido por minuto (ops:scheduler-heartbeat) reciente
 */
class OpsHealthCommand extends Command
{
    protected $description = 'Healthcheck de Docker para workers de cola y scheduler (exit 1 = no saludable)';

    protected $signature = 'ops:health {target : worker|scheduler} {--max-idle=120} {--max-busy=900} {--max-age=180}';

    public function handle() : int
    {
        $now = time();

        return match ($this->argument('target')) {
            'worker' => $this->worker($now),
            'scheduler' => $this->scheduler($now),
            default => $this->unhealthy('Destino desconocido: usa worker o scheduler.'),
        };
    }

    private function healthy(string $message) : int
    {
        $this->line($message);

        return self::SUCCESS;
    }

    private function scheduler(int $now) : int
    {
        $at = Heartbeat::scheduler();

        if ($at === null) {
            return $this->unhealthy('El scheduler no ha dado señales de vida.');
        }

        $age = $now - $at;

        return $age <= (int) $this->option('max-age')
            ? $this->healthy("Último latido hace {$age} s.")
            : $this->unhealthy("El scheduler no corre desde hace {$age} s.");
    }

    private function unhealthy(string $message) : int
    {
        $this->error($message);

        return self::FAILURE;
    }

    private function worker(int $now) : int
    {
        $beat = Heartbeat::worker();

        if ($beat === null) {
            return $this->unhealthy('El worker no ha dado señales de vida.');
        }

        if ($beat['busy_since'] !== null) {
            $busyFor = $now - $beat['busy_since'];

            return $busyFor <= (int) $this->option('max-busy')
                ? $this->healthy("Trabajo en curso desde hace {$busyFor} s.")
                : $this->unhealthy("Un trabajo lleva {$busyFor} s sin terminar (tope " . (int) $this->option('max-busy') . ' s).');
        }

        $idleFor = $now - $beat['at'];

        return $idleFor <= (int) $this->option('max-idle')
            ? $this->healthy("Último latido hace {$idleFor} s.")
            : $this->unhealthy("Sin latidos desde hace {$idleFor} s: el worker está colgado.");
    }
}
