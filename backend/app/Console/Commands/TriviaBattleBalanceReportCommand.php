<?php

namespace App\Console\Commands;

use App\Domains\Games\Trivia\Services\TriviaBattleBalanceReport;
use Illuminate\Console\Command;

/**
 * Informe de balance de Trivia Battle: uso, efectividad y economía de energía
 * de las habilidades, con alertas cuando hay datos suficientes.
 */
class TriviaBattleBalanceReportCommand extends Command
{
    protected $description = 'Informe de balance de Trivia Battle (uso de habilidades, energía y alertas)';
    protected $signature = 'trivia:battle-report {--days=30 : Ventana en días (0 = todo el historial)} {--json : Salida JSON}';

    public function handle(TriviaBattleBalanceReport $reports) : int
    {
        $days = (int) $this->option('days');
        $report = $reports->generate($days > 0 ? now()->subDays($days) : null);

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->info("Partidas Battle terminadas: {$report['games']} · Jugadores: {$report['players']}");
        if ($report['games'] === 0) {
            return self::SUCCESS;
        }

        $this->table(
            ['Habilidad', 'Usos', '% de usos', 'Energía gastada', 'Victoria al usar', 'Aplicó', 'Bloqueada', 'Sin efecto'],
            collect($report['abilities'])->map(fn (array $r, string $key) => [
                $key, $r['uses'], round($r['usage_share'] * 100) . ' %', $r['energy_spent'],
                $r['win_rate_when_used'] === null ? '—' : round($r['win_rate_when_used'] * 100) . ' %',
                $r['applied'] ?? '—', $r['blocked'] ?? '—', $r['ineffective'] ?? '—',
            ])->values()->all(),
        );
        $this->line("Energía sin gastar al terminar (media): {$report['energy']['avg_unused_at_end']} · Habilidades por jugador: {$report['energy']['avg_abilities_per_player']}");

        foreach ($report['alerts'] as $alert) {
            $this->warn('• ' . $alert);
        }

        return self::SUCCESS;
    }
}
