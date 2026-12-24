<?php

namespace App\Console\Commands;

use App\Domains\Games\Stop\Services\StopRetention;
use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Throwable;

class StopPruneCommand extends Command
{
    protected $description = 'Borra salas de Stop terminadas o canceladas antiguas y palabras pendientes sin votos';
    protected $signature = 'stop:prune {--dry-run : Solo cuenta lo que se borraría}';

    public function handle(StopRetention $retention) : int
    {
        $status = 'SUCCESS';
        $dryRun = (bool) $this->option('dry-run');

        try {
            $r = $retention->prune(null, $dryRun);
            $output = ($dryRun ? 'Stop (simulación): se borrarían ' : 'Stop: borradas ') . "{$r['rooms']} salas antiguas y {$r['pending_words']} palabras pendientes sin votos.";
        } catch (Throwable $e) {
            $status = 'ERROR';
            $output = 'Error al ejecutar la tarea: ' . $e->getMessage();
            $this->error($output);
        }

        if (! $dryRun) {
            try {
                app(CommandService::class)->logCommandExecution($this->signature, $output, $status);
            } catch (Throwable $logEx) {
                $this->error('No se pudo registrar la ejecución del comando: ' . $logEx->getMessage());
            }
        }

        if ($status === 'SUCCESS') {
            $this->info($output);
        }

        return $status === 'SUCCESS' ? self::SUCCESS : self::FAILURE;
    }
}
