<?php

namespace App\Console\Commands;

use App\Domains\Games\Stop\Services\StopHealth;
use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Salud de Stop: partidas atascadas, retraso al cerrar rondas y colas. Con alertas sale con error y deja un log crítico. */
class StopHealthCommand extends Command
{
    protected $description = 'Revisa la salud de Stop (rondas atascadas, retraso de cierre, cola de jobs y de moderación)';
    protected $signature = 'stop:health {--json : Salida JSON}';

    public function handle(StopHealth $health) : int
    {
        try {
            $report = $health->snapshot();
        } catch (Throwable $e) {
            $this->error('No se pudo calcular la salud de Stop: ' . $e->getMessage());

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return $report['alerts'] === [] ? self::SUCCESS : self::FAILURE;
        }

        $l = $report['live'];
        $c = $report['close_latency'];
        $this->info("En juego: {$l['playing_games']} partidas ({$l['players_in_play']} jugadores) · Salas en espera: {$l['waiting_rooms']}");
        $this->line('Cierre de rondas (última hora): ' . ($c['samples'] === 0 ? 'sin datos' : "{$c['samples']} rondas · media {$c['avg_seconds']} s · p95 {$c['p95_seconds']} s · máx {$c['max_seconds']} s"));
        $this->line("Cola «{$report['queue']['name']}»: " . ($report['queue']['size'] ?? 'tamaño no disponible'));

        $output = $report['alerts'] === [] ? 'Stop: sin alertas.' : 'Stop: ' . count($report['alerts']) . ' alerta(s): ' . implode(' | ', $report['alerts']);
        foreach ($report['alerts'] as $alert) {
            $this->warn('• ' . $alert);
        }
        if ($report['alerts'] === []) {
            $this->info($output);
        } else {
            Log::critical('[Stop] ' . $output);
        }

        try {
            app(CommandService::class)->logCommandExecution($this->signature, $output, $report['alerts'] === [] ? 'SUCCESS' : 'ERROR');
        } catch (Throwable $logEx) {
            $this->error('No se pudo registrar la ejecución del comando: ' . $logEx->getMessage());
        }

        return $report['alerts'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
