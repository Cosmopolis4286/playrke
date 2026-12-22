<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Enums\TriviaBattleAbility;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Telemetría de balance de Trivia Battle, calculada solo con lo que el motor ya
 * registra (`trivia_game_events`, `trivia_battle_players`, `trivia_scores`): no
 * añade escrituras al flujo de juego. Sirve para decidir con datos si costos,
 * enfriamientos y ganancias de energía necesitan ajuste.
 *
 * Limitación: la "tasa de victoria al usar" es correlacional (los buenos
 * jugadores también usan más habilidades); es una señal, no una prueba.
 */
final class TriviaBattleBalanceReport
{
    public const DOMINANT_USAGE_SHARE = 0.40;
    public const HIGH_UNUSED_ENERGY = 50;
    public const HIGH_WIN_RATE = 0.65;
    public const IGNORED_USAGE_SHARE = 0.05;
    public const LOW_WIN_RATE = 0.35;
    /** Partidas mínimas para emitir alertas (con menos solo se informan cifras). */
    public const MIN_GAMES_FOR_ALERTS = 20;

    /** @param array<string, mixed> $report @return list<string> */
    public function alerts(array $report) : array
    {
        $alerts = [];
        if ($report['games'] < self::MIN_GAMES_FOR_ALERTS) {
            return ["Solo {$report['games']} partidas terminadas: se necesitan al menos " . self::MIN_GAMES_FOR_ALERTS . ' para emitir alertas de balance.'];
        }

        foreach ($report['abilities'] as $key => $row) {
            $label = TriviaBattleAbility::from($key)->label();
            if ($row['usage_share'] >= self::DOMINANT_USAGE_SHARE) {
                $alerts[] = "{$label} concentra el " . round($row['usage_share'] * 100) . ' % de los usos: considerar subir su costo o enfriamiento.';
            }
            if ($row['usage_share'] <= self::IGNORED_USAGE_SHARE) {
                $alerts[] = "{$label} casi no se usa (" . round($row['usage_share'] * 100) . ' %): considerar bajar su costo o revisar su utilidad.';
            }
            if ($row['win_rate_when_used'] !== null && $row['uses'] >= self::MIN_GAMES_FOR_ALERTS) {
                if ($row['win_rate_when_used'] >= self::HIGH_WIN_RATE) {
                    $alerts[] = "Quien usa {$label} gana el " . round($row['win_rate_when_used'] * 100) . ' % de las veces: posible exceso de poder (señal correlacional).';
                } elseif ($row['win_rate_when_used'] <= self::LOW_WIN_RATE) {
                    $alerts[] = "Quien usa {$label} gana solo el " . round($row['win_rate_when_used'] * 100) . ' %: posible habilidad débil o de pánico.';
                }
            }
        }

        if ($report['energy']['avg_unused_at_end'] >= self::HIGH_UNUSED_ENERGY) {
            $alerts[] = 'Los jugadores terminan con ' . $report['energy']['avg_unused_at_end'] . ' de energía sin gastar: las habilidades son caras o la energía abunda.';
        }

        return $alerts;
    }

    /**
     * @return array{
     *   games: int,
     *   players: int,
     *   abilities: array<string, array<string, mixed>>,
     *   energy: array<string, float>,
     *   alerts: list<string>
     * }
     */
    public function generate(?CarbonInterface $since = null) : array
    {
        $pgsql = DB::connection('pgsql_trivia');

        $gameIds = $pgsql->table('trivia_games as g')
            ->join('trivia_rooms as r', 'r.id', '=', 'g.room_id')
            ->where('r.ruleset', 'battle')
            ->where('g.status', 'finished')
            ->when($since, fn ($q) => $q->where('g.updated_at', '>=', $since))
            ->pluck('g.id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $report = ['games' => count($gameIds), 'players' => 0, 'abilities' => [], 'energy' => [], 'alerts' => []];
        if ($gameIds === []) {
            return $report;
        }

        $winners = $this->winnersByGame($gameIds);
        $uses = $this->abilityUses($gameIds);
        $outcomes = $this->outcomesBySequence($gameIds);

        $players = $pgsql->table('trivia_battle_players')->whereIn('game_id', $gameIds)->get(['energy']);
        $report['players'] = $players->count();
        $report['energy'] = [
            'avg_unused_at_end' => $players->isEmpty() ? 0.0 : round((float) $players->avg('energy'), 1),
            'avg_abilities_per_player' => $players->isEmpty() ? 0.0 : round(count($uses) / $players->count(), 2),
        ];

        $total = max(1, count($uses));
        foreach (TriviaBattleAbility::cases() as $ability) {
            $mine = array_values(array_filter($uses, fn (array $u) => $u['ability'] === $ability->value));
            $count = count($mine);
            $won = count(array_filter($mine, fn (array $u) => in_array($u['actor'], $winners[$u['game_id']] ?? [], true)));

            $row = [
                'uses' => $count,
                'usage_share' => round($count / $total, 3),
                'energy_spent' => $count * $ability->cost(),
                'win_rate_when_used' => $count > 0 ? round($won / $count, 3) : null,
            ];

            if ($ability->isAttack()) {
                $tally = ['applied' => 0, 'blocked' => 0, 'ineffective' => 0];
                foreach ($mine as $use) {
                    $outcome = $outcomes[$use['game_id']][$use['sequence']] ?? null;
                    match (true) {
                        $outcome === TriviaBattleEffectResolver::OUTCOME_APPLIED => $tally['applied']++,
                        in_array($outcome, [TriviaBattleEffectResolver::OUTCOME_BLOCKED_BY_SHIELD, TriviaBattleEffectResolver::OUTCOME_BLOCKED_BY_IMMUNITY], true) => $tally['blocked']++,
                        default => $tally['ineffective']++,
                    };
                }
                $row += $tally;
            }

            $report['abilities'][$ability->value] = $row;
        }

        $report['alerts'] = $this->alerts($report);

        return $report;
    }

    /**
     * @param list<string> $gameIds
     *
     * @return list<array{game_id: string, actor: string, ability: string, sequence: int}>
     */
    private function abilityUses(array $gameIds) : array
    {
        return DB::connection('pgsql_trivia')->table('trivia_game_events')
            ->whereIn('game_id', $gameIds)
            ->where('type', TriviaBattleAbilityService::EVENT_ABILITY)
            ->get(['game_id', 'player_id', 'payload', 'sequence'])
            ->map(fn ($e) => [
                'game_id' => (string) $e->game_id,
                'actor' => (string) $e->player_id,
                'ability' => (string) (json_decode((string) $e->payload, true)['ability'] ?? ''),
                'sequence' => (int) $e->sequence,
            ])
            ->filter(fn (array $u) => TriviaBattleAbility::tryFrom($u['ability']) !== null)
            ->values()
            ->all();
    }

    /**
     * @param list<string> $gameIds
     *
     * @return array<string, array<int, string>> partida → secuencia de la habilidad → resultado
     */
    private function outcomesBySequence(array $gameIds) : array
    {
        $map = [];
        $events = DB::connection('pgsql_trivia')->table('trivia_game_events')
            ->whereIn('game_id', $gameIds)
            ->where('type', TriviaBattleService::EVENT_RESOLUTION)
            ->get(['game_id', 'payload']);

        foreach ($events as $event) {
            foreach ((json_decode((string) $event->payload, true)['outcomes'] ?? []) as $sequence => $outcome) {
                $map[(string) $event->game_id][(int) $sequence] = (string) $outcome;
            }
        }

        return $map;
    }

    /**
     * Ganadores (puede haber empate) por partida: mayor puntaje final.
     *
     * @param list<string> $gameIds
     *
     * @return array<string, list<string>>
     */
    private function winnersByGame(array $gameIds) : array
    {
        $winners = [];
        $max = [];
        foreach (DB::connection('pgsql_trivia')->table('trivia_scores')->whereIn('game_id', $gameIds)->get(['game_id', 'player_id', 'final_score']) as $row) {
            $g = (string) $row->game_id;
            $score = (int) $row->final_score;
            if ($score > ($max[$g] ?? -1)) {
                $max[$g] = $score;
                $winners[$g] = [(string) $row->player_id];
            } elseif ($score === $max[$g]) {
                $winners[$g][] = (string) $row->player_id;
            }
        }

        return $winners;
    }
}
