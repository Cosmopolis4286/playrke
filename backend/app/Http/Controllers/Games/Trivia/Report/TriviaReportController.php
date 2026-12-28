<?php

namespace App\Http\Controllers\Games\Trivia\Report;

use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Models\TriviaSkillRating;
use App\Http\Controllers\Controller;
use App\Support\ShortCache;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controlador de reportes de Trivia.
 *
 * Responsabilidades:
 * - Generar reportes de ganadores
 * - Generar reportes de ventas
 * - Mostrar estadísticas del juego
 *
 * NO contiene lógica de dominio ni mensajes de error.
 */
final class TriviaReportController extends Controller
{
    /**
     * Clasificación global de Trivia (nuevo sistema DDD).
     * Ruta: GET /trivia/leaderboard
     *
     * Fuente de verdad: trivia_scores (pgsql_trivia) + users (MySQL).
     * trivia_scores.player_id = users.id (referencia externa, sin FK).
     */
    public function leaderboard(Request $request) : Response
    {
        $period = in_array($request->get('period', 'all'), ['week', 'month'], true) ? $request->get('period') : 'all'; // all | month | week

        // El ranking recorre todos los puntajes (crece con la historia) y es igual para todos: se comparte un minuto.
        // El periodo «all» recorre todo el histórico: se cachea más tiempo (config/rankings.php).
        $ttl = $period === 'all' ? (int) config('rankings.trivia_all_cache_seconds', 300) : (int) config('trivia.reports.cache_seconds', 60);
        $data = ShortCache::remember("trivia:leaderboard:{$period}", $ttl, fn () => $this->leaderboardData($period));

        return Inertia::render('Games/Trivia/Leaderboard', ['players' => $data['players'], 'period' => $period, 'globalStats' => $data['globalStats'], 'generatedAt' => $data['generatedAt']]);
    }

    /**
     * Ranking de habilidad (Elo): jugadores con el mínimo de partidas, con tier. Solo username, sin ids.
     * Ruta: GET /trivia/skill-ranking?tier=
     */
    public function skillRanking(Request $request) : Response
    {
        $tier = $request->query('tier');
        $tier = is_string($tier) && array_key_exists($tier, TriviaSkillRating::TIERS) ? $tier : null;
        $min = max(1, (int) config('rankings.skill_min_games', 5));
        $userId = (string) $request->user()->id;

        $rows = ShortCache::remember('trivia:skill-ranking:' . ($tier ?? 'all'), (int) config('trivia.reports.cache_seconds', 60), function() use ($tier, $min) {
            $ratings = TriviaSkillRating::query()->where('games_played', '>=', $min)
                ->when($tier, fn ($q) => $q->where('tier', $tier))
                ->orderByDesc('rating')->orderByDesc('wins')->orderBy('user_id')
                ->limit((int) config('rankings.skill_size', 100))->get();
            $names = DB::table('users')->whereIn('id', $ratings->pluck('user_id'))
                ->select('id', DB::raw(\App\Domains\Games\Trivia\Services\TriviaPlayerName::sql() . ' as display_name'))->get()->keyBy('id');

            return $ratings->values()->map(fn (TriviaSkillRating $r, int $i) => [
                'rank' => $i + 1,
                '_user_id' => (string) $r->user_id,
                'name' => $names->get($r->user_id)?->display_name ?? \App\Domains\Games\Trivia\Services\TriviaPlayerName::FALLBACK,
                'rating' => $r->rating,
                'peak_rating' => $r->peak_rating,
                'tier' => $r->tier,
                'tier_label' => $r->tier_label,
                'tier_color' => $r->tier_color,
                'games_played' => $r->games_played,
                // «wins» del rating cuenta podios (top 3), no solo el primer puesto.
                'podiums' => $r->wins,
                'win_rate' => $r->win_rate,
            ])->all();
        });

        $players = array_map(function(array $row) use ($userId) : array {
            $row['is_me'] = $row['_user_id'] === $userId;
            unset($row['_user_id']);

            return $row;
        }, $rows);

        $mine = TriviaSkillRating::query()->where('user_id', $userId)->first();
        $me = null;
        if ($mine) {
            $ranked = $mine->games_played >= $min;
            $me = [
                'rating' => $mine->rating, 'tier' => $mine->tier, 'tier_label' => $mine->tier_label, 'games_played' => $mine->games_played,
                'rank' => $ranked ? 1 + TriviaSkillRating::query()->where('games_played', '>=', $min)->where(function($q) use ($mine) {
                    $q->where('rating', '>', $mine->rating)
                        ->orWhere(fn ($t) => $t->where('rating', $mine->rating)->where('wins', '>', $mine->wins))
                        ->orWhere(fn ($t) => $t->where('rating', $mine->rating)->where('wins', $mine->wins)->where('user_id', '<', $mine->user_id));
                })->count() : null,
            ];
        }

        return Inertia::render('Games/Trivia/SkillRanking', ['players' => $players, 'tier' => $tier, 'me' => $me, 'minGames' => $min]);
    }

    /**
     * Estadísticas globales del sistema de Trivia (nuevo sistema DDD).
     * Ruta: GET /trivia/stats
     */
    public function stats() : Response
    {
        // Una veintena de agregados sobre todas las partidas, iguales para todos: se comparten un minuto.
        return Inertia::render('Games/Trivia/Stats', ShortCache::remember('trivia:stats', (int) config('trivia.reports.cache_seconds', 60), fn () => $this->statsData()));
    }

    /** @return array{players: list<array<string, mixed>>, globalStats: array<string, mixed>, generatedAt: string} */
    private function leaderboardData(string $period) : array
    {
        $pgsql = DB::connection('pgsql_trivia');

        // ── Agrupación de scores por jugador ─────────────────────────────────
        $scoresQuery = $pgsql->table('trivia_scores')
            ->whereNull('trivia_scores.deleted_at')
            ->selectRaw(implode(', ', [
                'player_id',
                'COUNT(*)                                    AS games_played',
                'SUM(final_score)                            AS total_score',
                'SUM(correct_answers)                        AS total_correct',
                'SUM(wrong_answers)                          AS total_wrong',
                'SUM(CASE WHEN is_winner THEN 1 ELSE 0 END) AS wins',
                'MAX(final_score)                            AS best_score',
                'MAX(max_streak)                             AS best_streak',
                'ROUND(AVG(average_response_time_ms))        AS avg_response_ms',
            ]));

        if ($period === 'week') {
            $scoresQuery->where('trivia_scores.created_at', '>=', now()->subWeek());
        } elseif ($period === 'month') {
            $scoresQuery->where('trivia_scores.created_at', '>=', now()->subMonth());
        }

        $scores = $scoresQuery
            ->groupBy('player_id')
            // «all» exige un mínimo de partidas (una racha afortunada no desplaza a quien juega mucho).
            ->when($period === 'all', fn ($q) => $q->havingRaw('COUNT(*) >= ?', [max(1, (int) config('rankings.trivia_min_games', 3))]))
            // Desempate determinista: mismo puntaje → más victorias → id.
            ->orderByDesc('total_score')
            ->orderByRaw('SUM(CASE WHEN is_winner THEN 1 ELSE 0 END) DESC')
            ->orderBy('player_id')
            ->limit(100)
            ->get();

        $globalStats = [
            'total_games' => $pgsql->table('trivia_games')->whereNull('deleted_at')
                ->when($period === 'week', fn ($q) => $q->where('started_at', '>=', now()->subWeek()))
                ->when($period === 'month', fn ($q) => $q->where('started_at', '>=', now()->subMonth()))
                ->where('status', 'finished')->count(),
            'total_players' => 0,
            'top_score' => 0,
            'top_name' => '-',
        ];

        if ($scores->isEmpty()) {
            return ['players' => [], 'globalStats' => $globalStats, 'generatedAt' => now()->toIso8601String()];
        }

        // ── Obtener datos de usuarios desde MySQL ─────────────────────────────
        $playerIds = $scores->pluck('player_id')->all();

        // Sin 'email' y solo el nombre de usuario (no nombre y apellido): el ranking lo ve cualquier usuario
        // autenticado, igual que la sala de espera y el marcador (TriviaPlayerName).
        $users = DB::table('users')
            ->whereIn('id', $playerIds)
            ->select('id', DB::raw(\App\Domains\Games\Trivia\Services\TriviaPlayerName::sql() . ' as display_name'))
            ->get()
            ->keyBy('id');

        // ── Obtener premios desde trivia_participants ──────────────────────────
        $prizes = $pgsql->table('trivia_participants')
            ->whereNull('deleted_at')
            ->whereIn('user_id', $playerIds)
            ->selectRaw('user_id, SUM(prize_won) AS total_prizes, COUNT(*) AS rooms_entered')
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        // ── Combinar y calcular métricas derivadas ────────────────────────────
        $players = $scores->values()->map(function($row, $index) use ($users, $prizes) {
            $user = $users->get($row->player_id);
            $prize = $prizes->get($row->player_id);

            $totalAnswers = (int) $row->total_correct + (int) $row->total_wrong;
            $accuracy = $totalAnswers > 0
                ? round(($row->total_correct / $totalAnswers) * 100, 1)
                : 0.0;

            $winRate = (int) $row->games_played > 0
                ? round(((int) $row->wins / (int) $row->games_played) * 100, 1)
                : 0.0;

            return [
                'rank' => $index + 1,
                'name' => ($user?->display_name ?: null) ?? \App\Domains\Games\Trivia\Services\TriviaPlayerName::FALLBACK,
                'games_played' => (int) $row->games_played,
                'total_score' => (int) $row->total_score,
                'total_correct' => (int) $row->total_correct,
                'total_wrong' => (int) $row->total_wrong,
                'wins' => (int) $row->wins,
                'best_score' => (int) $row->best_score,
                'best_streak' => (int) $row->best_streak,
                'avg_response_ms' => (int) $row->avg_response_ms,
                'total_prizes' => (float) ($prize?->total_prizes ?? 0),
                'rooms_entered' => (int) ($prize?->rooms_entered ?? 0),
                'accuracy' => $accuracy,
                'win_rate' => $winRate,
            ];
        })->all();

        // Completar stats con datos ya calculados
        $globalStats['total_players'] = count($players);
        $globalStats['top_score'] = $players[0]['total_score'] ?? 0;
        $globalStats['top_name'] = $players[0]['name'] ?? '-';

        return ['players' => $players, 'globalStats' => $globalStats, 'generatedAt' => now()->toIso8601String()];
    }

    /** @return array<string, mixed> */
    private function statsData() : array
    {
        $pgsql = DB::connection('pgsql_trivia');

        // Un solo recorrido por tabla (agregados FILTER) en vez de uno por cifra: antes eran ~20 consultas, cada una
        // leyendo la tabla entera (la de participantes, cinco veces).

        // ── Salas ────────────────────────────────────────────────────────────
        $rooms = TriviaRoom::query()->selectRaw(
            "COUNT(*) AS total, COUNT(*) FILTER (WHERE status = 'waiting') AS waiting, COUNT(*) FILTER (WHERE status = 'playing') AS playing, "
            . "COUNT(*) FILTER (WHERE status = 'closed') AS finished, COUNT(*) FILTER (WHERE status = 'cancelled') AS cancelled",
        )->toBase()->first();
        $roomStats = [
            'total' => (int) $rooms->total,
            'waiting' => (int) $rooms->waiting,
            'playing' => (int) $rooms->playing,
            'finished' => (int) $rooms->finished,
            'cancelled' => (int) $rooms->cancelled,
        ];

        // ── Juegos ───────────────────────────────────────────────────────────
        $games = $pgsql->table('trivia_games')->whereNull('deleted_at')->selectRaw(
            "COUNT(*) AS total, COUNT(*) FILTER (WHERE status = 'finished') AS finished, COUNT(*) FILTER (WHERE status = 'playing') AS playing",
        )->first();
        $gameStats = [
            'total' => (int) $games->total,
            'finished' => (int) $games->finished,
            'playing' => (int) $games->playing,
        ];

        // ── Preguntas ────────────────────────────────────────────────────────
        $questions = TriviaQuestion::query()->selectRaw('COUNT(*) AS total, COUNT(*) FILTER (WHERE is_active) AS active')->toBase()->first();
        $questionStats = [
            'total' => (int) $questions->total,
            'active' => (int) $questions->active,
            'by_difficulty' => TriviaQuestion::selectRaw('difficulty, COUNT(*) as total')
                ->groupBy('difficulty')
                ->pluck('total', 'difficulty'),
            'categories' => TriviaQuestion::selectRaw('category, COUNT(*) as total')
                ->whereNotNull('category')
                ->groupBy('category')
                ->orderByDesc('total')
                ->limit(10)
                ->get(),
        ];

        // ── Participantes ────────────────────────────────────────────────────
        $participants = $pgsql->table('trivia_participants')->whereNull('deleted_at')->selectRaw(
            "COUNT(*) AS total, COUNT(DISTINCT user_id) AS unique_users, COUNT(*) FILTER (WHERE status = 'winner') AS winners, "
            . "COUNT(*) FILTER (WHERE status = 'abandoned') AS abandoned, COALESCE(SUM(prize_won), 0) AS total_prizes",
        )->first();
        $participantStats = [
            'total' => (int) $participants->total,
            'unique_users' => (int) $participants->unique_users,
            'winners' => (int) $participants->winners,
            'abandoned' => (int) $participants->abandoned,
            'total_prizes' => (float) $participants->total_prizes,
        ];

        // ── Scores (top 10 jugadores por puntuación total) ───────────────────
        $topPlayers = $pgsql->table('trivia_scores')
            ->whereNull('trivia_scores.deleted_at')
            ->selectRaw('player_id, SUM(final_score) as total_score, SUM(correct_answers) as correct, COUNT(*) as games_played, SUM(CASE WHEN is_winner THEN 1 ELSE 0 END) as wins')
            ->groupBy('player_id')
            ->orderByDesc('total_score')
            ->limit(10)
            ->get();

        // ── Actividad mensual (últimos 6 meses, formato ISO para PostgreSQL) ──
        $monthlyActivity = $pgsql->table('trivia_games')
            ->whereNull('deleted_at')
            ->whereNotNull('started_at')
            ->selectRaw("TO_CHAR(started_at, 'YYYY-MM') as month, COUNT(*) as games, SUM(player_count) as players")
            ->groupByRaw("TO_CHAR(started_at, 'YYYY-MM')")
            ->orderByDesc('month')
            ->limit(6)
            ->get();

        // ── Tiempo promedio de respuesta y tasa de aciertos (desde trivia_scores, un solo recorrido) ──
        $scoreTotals = $pgsql->table('trivia_scores')->whereNull('deleted_at')->selectRaw(
            'AVG(average_response_time_ms) FILTER (WHERE average_response_time_ms > 0) AS avg_ms, '
            . 'COALESCE(SUM(correct_answers), 0) AS correct, COALESCE(SUM(correct_answers + wrong_answers), 0) AS answers',
        )->first();
        $avgResponseMs = (int) $scoreTotals->avg_ms;
        $totalCorrect = (int) $scoreTotals->correct;
        $totalAnswers = (int) $scoreTotals->answers;
        $accuracyRate = $totalAnswers > 0 ? round(($totalCorrect / $totalAnswers) * 100, 1) : 0;

        return [
            'roomStats' => $roomStats,
            'gameStats' => $gameStats,
            'questionStats' => $questionStats,
            'participantStats' => $participantStats,
            'topPlayers' => $topPlayers,
            'monthlyActivity' => $monthlyActivity,
            'avgResponseMs' => $avgResponseMs,
            'accuracyRate' => $accuracyRate,
            'generatedAt' => now()->toIso8601String(),
        ];
    }
}
