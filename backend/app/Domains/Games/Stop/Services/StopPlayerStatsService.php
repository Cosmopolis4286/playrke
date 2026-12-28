<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopPlayerStat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Estadísticas acumuladas y ranking de Stop.
 *
 * Se guardan en su propia tabla porque la retención borra las partidas terminadas. Solo cuenta quien
 * jugó la partida hasta el final (no salió antes). Los incrementos son atómicos: dos partidas que
 * terminan a la vez para el mismo jugador no se pisan.
 */
final class StopPlayerStatsService
{
    private const LEADERBOARD_CACHE_KEY = 'stop:leaderboard';

    /**
     * @return array{games_played: int, games_won: int, win_rate: float, total_points: int, best_game_score: int, answers_total: int, answers_valid: int, valid_rate: float, stops_pressed: int, rank: int|null}
     */
    public function forUser(string $userId) : array
    {
        $stat = StopPlayerStat::query()->find($userId);

        return $this->present($stat, $this->rankOf($stat));
    }

    public function leaderboard() : array
    {
        return Cache::remember(self::LEADERBOARD_CACHE_KEY, (int) config('stop.stats.cache_seconds'), function() : array {
            $rows = $this->rankedQuery()
                ->join('users', 'users.id', '=', 'stop_player_stats.user_id')
                ->orderByDesc('games_won')->orderByDesc('total_points')->orderBy('stop_player_stats.user_id')
                ->limit((int) config('stop.stats.leaderboard_size'))
                ->get(['stop_player_stats.user_id', 'stop_player_stats.games_played', 'stop_player_stats.games_won', 'stop_player_stats.total_points', 'users.username']);

            $out = [];
            foreach ($rows as $i => $row) {
                $out[] = [
                    'rank' => $i + 1,
                    'user_id' => (string) $row->user_id,
                    'name' => trim((string) $row->username) ?: 'Jugador',
                    'games_played' => (int) $row->games_played,
                    'games_won' => (int) $row->games_won,
                    'total_points' => (int) $row->total_points,
                ];
            }

            return $out;
        });
    }

    /**
     * Mejores jugadores: más victorias y, a igualdad, más puntos. Los nombres son el usuario, nunca el nombre real.
     *
     * @return list<array{rank: int, user_id: string, name: string, games_played: int, games_won: int, total_points: int}>
     */
    /**
     * Ranking para un jugador: sin ids de usuario (solo username) y con `is_me` en su fila. La lista compartida
     * (en caché) conserva el id internamente.
     *
     * @return list<array<string, mixed>>
     */
    public function leaderboardFor(string $userId) : array
    {
        return array_map(function(array $row) use ($userId) : array {
            $row['is_me'] = $row['user_id'] === $userId;
            unset($row['user_id']);

            return $row;
        }, $this->leaderboard());
    }

    /**
     * Suma una partida terminada a las estadísticas de sus jugadores. Idempotente por partida: no se llama dos
     * veces porque la partida solo termina una vez (guardia de estado en StopGameService); si esa guardia
     * fallara, el efecto sería contar una partida de más, no perder datos.
     * Nunca lanza: un fallo aquí no debe afectar a la partida que ya terminó.
     */
    public function recordFinishedGame(string $gameId) : void
    {
        try {
            if (app(StopPracticeService::class)->isPractice($gameId)) {
                return; // la práctica contra bots no cuenta para el ranking
            }
            $this->record($gameId);
            Cache::forget(self::LEADERBOARD_CACHE_KEY);
        } catch (Throwable $e) {
            Log::warning('[Stop] no se pudieron guardar las estadísticas de la partida', ['game_id' => $gameId, 'error' => $e->getMessage()]);
        }
    }

    /** @return array<string, int|float|null> */
    private function present(?StopPlayerStat $stat, ?int $rank) : array
    {
        $played = (int) ($stat->games_played ?? 0);
        $answers = (int) ($stat->answers_total ?? 0);

        return [
            'games_played' => $played,
            'games_won' => (int) ($stat->games_won ?? 0),
            'win_rate' => $played > 0 ? round(((int) $stat->games_won) / $played, 3) : 0.0,
            'total_points' => (int) ($stat->total_points ?? 0),
            'best_game_score' => (int) ($stat->best_game_score ?? 0),
            'answers_total' => $answers,
            'answers_valid' => (int) ($stat->answers_valid ?? 0),
            'valid_rate' => $answers > 0 ? round(((int) $stat->answers_valid) / $answers, 3) : 0.0,
            'stops_pressed' => (int) ($stat->stops_pressed ?? 0),
            'rank' => $rank,
        ];
    }

    /** Solo los que cumplen el mínimo de partidas. */
    private function rankedQuery() : \Illuminate\Database\Eloquent\Builder
    {
        return StopPlayerStat::query()->where('stop_player_stats.games_played', '>=', (int) config('stop.stats.min_games_for_ranking'));
    }

    /** Puesto del jugador (1 = el mejor) o null si aún no cumple el mínimo de partidas. */
    private function rankOf(?StopPlayerStat $stat) : ?int
    {
        if (! $stat || $stat->games_played < (int) config('stop.stats.min_games_for_ranking')) {
            return null;
        }

        // Cuántos están por delante: más victorias, o las mismas con más puntos (mismo criterio que el ranking).
        // Con el mismo desempate que el ranking (victorias, puntos y, por último, id): el puesto propio coincide con la tabla.
        return 1 + $this->rankedQuery()->where(function($q) use ($stat) {
            $q->where('games_won', '>', $stat->games_won)
                ->orWhere(fn ($t) => $t->where('games_won', $stat->games_won)->where('total_points', '>', $stat->total_points))
                ->orWhere(fn ($t) => $t->where('games_won', $stat->games_won)->where('total_points', $stat->total_points)->where('stop_player_stats.user_id', '<', $stat->user_id));
        })->count();
    }

    private function record(string $gameId) : void
    {
        $players = StopPlayer::query()->where('game_id', $gameId)->whereNull('left_at')->get(['user_id', 'total_score', 'position']);
        if ($players->isEmpty()) {
            return;
        }

        $userIds = $players->pluck('user_id')->map(fn ($id) => (string) $id)->all();
        $answers = DB::table('stop_answers')
            ->join('stop_rounds', 'stop_rounds.id', '=', 'stop_answers.round_id')
            ->where('stop_rounds.game_id', $gameId)->whereIn('stop_answers.user_id', $userIds)
            ->whereNull('stop_answers.deleted_at')
            ->groupBy('stop_answers.user_id')
            ->selectRaw("stop_answers.user_id, COUNT(*) AS total, SUM(CASE WHEN stop_answers.status = 'valid' THEN 1 ELSE 0 END) AS valid")
            ->get()->keyBy(fn ($r) => (string) $r->user_id);
        $stops = DB::table('stop_rounds')->where('game_id', $gameId)->whereIn('stopped_by_user_id', $userIds)->whereNull('deleted_at')
            ->groupBy('stopped_by_user_id')->selectRaw('stopped_by_user_id AS user_id, COUNT(*) AS total')->get()->keyBy(fn ($r) => (string) $r->user_id);

        // Ganar en una partida de un solo jugador (todos los demás salieron) no cuenta como victoria.
        $competitive = $players->count() >= 2;
        $now = now();

        DB::transaction(function() use ($players, $answers, $stops, $competitive, $now) : void {
            foreach ($players as $player) {
                $userId = (string) $player->user_id;
                // Fila vacía si no existe (ignora el choque con otra partida que la creó a la vez) y después incrementos atómicos.
                DB::table('stop_player_stats')->insertOrIgnore(['user_id' => $userId, 'created_at' => $now, 'updated_at' => $now]);
                $score = (int) $player->total_score;
                $won = $competitive && (int) $player->position === 1;

                DB::table('stop_player_stats')->where('user_id', $userId)->update([
                    'games_played' => DB::raw('games_played + 1'),
                    'games_won' => DB::raw('games_won + ' . ($won ? 1 : 0)),
                    'total_points' => DB::raw('total_points + ' . $score),
                    'best_game_score' => DB::raw('GREATEST(best_game_score, ' . $score . ')'),
                    'answers_total' => DB::raw('answers_total + ' . (int) ($answers[$userId]->total ?? 0)),
                    'answers_valid' => DB::raw('answers_valid + ' . (int) ($answers[$userId]->valid ?? 0)),
                    'stops_pressed' => DB::raw('stops_pressed + ' . (int) ($stops[$userId]->total ?? 0)),
                    'last_played_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });
    }
}
