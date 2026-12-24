<?php

namespace App\Console\Commands;

use App\Domains\Games\Stop\Services\StopBalanceReport;
use Illuminate\Console\Command;

/** Informe de balance de Stop: ritmo de las rondas, calidad de las respuestas y estado del diccionario. */
class StopBalanceReportCommand extends Command
{
    protected $description = 'Informe de balance de Stop (uso de ¡STOP!, respuestas, diccionario y alertas)';
    protected $signature = 'stop:report {--days=30 : Ventana en días (0 = todo el historial)} {--json : Salida JSON}';

    public function handle(StopBalanceReport $reports) : int
    {
        $days = (int) $this->option('days');
        $report = $reports->generate($days > 0 ? now()->subDays($days) : null);

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->info("Partidas terminadas: {$report['games']} · Canceladas: {$report['cancelled_games']} · Jugadores: {$report['players']} ({$report['avg_players_per_game']} por partida) · abandonos en juego: {$report['players_left']} · revanchas: {$report['rematches']}");
        $pct = fn (?float $v) => $v === null ? '—' : round($v * 100) . ' %';
        $i = $report['invitations'];
        $this->line("Invitaciones directas: {$i['sent']} · aceptadas: {$pct($i['acceptance_rate'])} de las respondidas");
        if ($report['games'] === 0) {
            return self::SUCCESS;
        }

        $r = $report['rounds'];
        $a = $report['answers'];
        $this->line("Rondas: {$r['closed']} · con ¡STOP!: {$pct($r['stop_rate'])} · tardan {$r['avg_stop_after_seconds']} s · penalizados: {$pct($r['penalty_rate'])}");
        $this->line("Respuestas: {$a['total']} · casillas rellenas: {$pct($a['fill_rate'])} · desconocidas: {$pct($a['unknown_rate'])} · inválidas: {$pct($a['invalid_rate'])}");

        $this->table(['Letra', 'Rondas', 'Respuestas', 'Desconocidas', 'Inválidas'], collect($report['letters'])->map(
            fn (array $l, string $letter) => [$letter, $l['rounds'], $l['answers'], $pct($l['unknown_rate']), $pct($l['invalid_rate'])],
        )->values()->all());

        $this->table(['Categoría', 'Respuestas', 'Desconocidas', 'Inválidas'], collect($report['categories'])->map(
            fn (array $c, string $name) => [$name, $c['answers'], $pct($c['unknown_rate']), $pct($c['invalid_rate'])],
        )->values()->all());

        if ($report['top_unknown_words'] !== []) {
            $this->line('Palabras desconocidas más escritas:');
            $this->table(['Palabra', 'Categoría', 'Veces'], array_map(fn (array $w) => [$w['word'], $w['category'], $w['times']], $report['top_unknown_words']));
        }

        if ($report['reports']['total'] > 0) {
            $this->line("Reportes de respuestas: {$report['reports']['total']} (ocultas a los demás: {$report['reports']['hidden_answers']}) · " . implode(' · ', array_map(fn ($k, $n) => "{$k} = {$n}", array_keys($report['reports']['by_reason']), $report['reports']['by_reason'])));
            $this->table(['Palabra más reportada', 'Veces'], array_map(fn (array $w) => [$w['word'], $w['times']], $report['reports']['top_words']));
        }

        $this->line('Diccionario: ' . implode(' · ', array_map(fn ($k, $n) => "{$k} = {$n}", array_keys($report['dictionary']), $report['dictionary'])));

        foreach ($report['alerts'] as $alert) {
            $this->warn('• ' . $alert);
        }

        return self::SUCCESS;
    }
}
