<?php

namespace App\Console\Commands;

use App\Domains\Games\Stop\Services\StopWatchdog;
use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Throwable;

class StopSweepCommand extends Command
{
    protected $description = 'Retoma partidas de Stop paradas (job perdido) y cancela salas abandonadas en espera';
    protected $signature = 'stop:sweep';

    public function handle(StopWatchdog $watchdog) : int
    {
        if (! config('stop.enabled')) {
            return self::SUCCESS;
        }

        $status = 'SUCCESS';

        try {
            $r = $watchdog->sweep();
            $output = "Stop: {$r['closed']} rondas cerradas, {$r['advanced']} partidas avanzadas, {$r['cancelled']} salas canceladas, {$r['errors']} con errores.";
        } catch (Throwable $e) {
            $status = 'ERROR';
            $output = 'Error al ejecutar la tarea: ' . $e->getMessage();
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

        return $status === 'SUCCESS' ? self::SUCCESS : self::FAILURE;
    }
}
