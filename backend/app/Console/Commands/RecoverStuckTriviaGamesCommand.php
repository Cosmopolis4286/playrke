<?php

namespace App\Console\Commands;

use App\Domains\Games\Trivia\Services\TriviaGameWatchdog;
use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Throwable;

class RecoverStuckTriviaGamesCommand extends Command
{
    protected $description = 'Retoma partidas de trivia paradas (job perdido, cola atrasada o estado de Redis perdido) antes de que la inactividad las termine con puntajes parciales';
    protected $signature = 'trivia:recover-stuck-games';

    public function handle(TriviaGameWatchdog $watchdog) : int
    {
        $status = 'SUCCESS';

        try {
            $r = $watchdog->sweep();
            $output = "Partidas retomadas: {$r['closed']} cerradas por tiempo, {$r['advanced']} avanzadas, {$r['recovered']} recuperadas sin estado, {$r['errors']} con errores.";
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
