<?php

namespace App\Console\Commands;

use App\Domains\Games\Trivia\Services\TriviaRetention;
use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Throwable;

class TriviaPruneCommand extends Command
{
    protected $description = 'Borra las respuestas, usos de poderes y eventos de partidas de trivia terminadas hace mucho (retención)';
    protected $signature = 'trivia:prune {--dry-run : Solo cuenta las partidas que se limpiarían}';

    public function handle(TriviaRetention $retention) : int
    {
        $status = 'SUCCESS';
        $dryRun = (bool) $this->option('dry-run');

        try {
            $r = $retention->prune(null, $dryRun);
            $output = ($dryRun ? 'Trivia (simulación): se limpiarían ' : 'Trivia: limpiadas ') . "{$r['games']} partidas ({$r['answers']} respuestas, {$r['powerups']} usos de poderes, {$r['events']} eventos).";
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
