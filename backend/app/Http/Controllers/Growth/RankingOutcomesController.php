<?php

namespace App\Http\Controllers\Growth;

use App\Domains\Games\Trivia\Models\TriviaSkillRating;
use App\Domains\Platform\WinEvent\Models\WinEvent;
use App\Http\Controllers\Controller;
use App\Support\ShortCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Rankings: tamaño de cada uno, distribución del ranking de habilidad, aplicaciones por día y estado de la caché. */
final class RankingOutcomesController extends Controller
{
    /** GET /admin/rankings/overview */
    public function overview() : JsonResponse
    {
        return response()->json(ShortCache::remember('rankings:overview', 120, fn () => $this->compute()));
    }

    public function page() : Response
    {
        return Inertia::render('Growth/RankingOutcomes', ['title' => 'Rankings']);
    }

    private function compute() : array
    {
        $pg = DB::connection('pgsql_trivia');
        $min = max(1, (int) config('rankings.skill_min_games', 5));

        $tiers = TriviaSkillRating::query()->selectRaw('tier, COUNT(*) AS players, ROUND(AVG(rating)) AS avg_rating')->groupBy('tier')->get()
            ->mapWithKeys(fn ($r) => [$r->tier => ['players' => (int) $r->players, 'avg_rating' => (int) $r->avg_rating]]);
        $skill = TriviaSkillRating::query()->selectRaw('COUNT(*) AS rated, COUNT(*) FILTER (WHERE games_played >= ?) AS ranked, COALESCE(MAX(rating), 0) AS top', [$min])->first();

        $applications = $pg->table('trivia_rating_applications')->where('applied_at', '>=', now()->subDays(30))
            ->groupBy(DB::raw('DATE(applied_at)'))->orderBy(DB::raw('DATE(applied_at)'))
            ->get([DB::raw('DATE(applied_at) AS day'), DB::raw('COUNT(*) AS games')])
            ->map(fn ($r) => ['day' => (string) $r->day, 'games' => (int) $r->games])->all();

        $triviaMin = max(1, (int) config('rankings.trivia_min_games', 3));
        $triviaRanked = (int) $pg->table($pg->table('trivia_scores')->whereNull('deleted_at')->groupBy('player_id')->havingRaw('COUNT(*) >= ?', [$triviaMin])->select('player_id'), 't')->count();

        $stopMin = (int) config('stop.stats.min_games_for_ranking');
        $stop = DB::table('stop_player_stats')->selectRaw('COUNT(*) AS total, SUM(CASE WHEN games_played >= ? THEN 1 ELSE 0 END) AS ranked', [$stopMin])->first();

        $winners = WinEvent::query()->where('prize_kind', WinEvent::PRIZE_MONEY)->whereNotNull('user_id')->where('created_at', '>=', now()->subDays(7))
            ->selectRaw('COUNT(*) AS events, COUNT(DISTINCT user_id) AS players')->first();

        $cacheKeys = [
            'win-events:leaderboard:10' => 'Ganadores semanales (landing)',
            'trivia:leaderboard:all' => 'Trivia · general',
            'trivia:leaderboard:month' => 'Trivia · mes',
            'trivia:leaderboard:week' => 'Trivia · semana',
            'trivia:skill-ranking:all' => 'Trivia · habilidad',
            'stop:leaderboard' => 'Stop',
        ];

        return [
            'skill' => [
                'rated' => (int) ($skill->rated ?? 0), 'ranked' => (int) ($skill->ranked ?? 0), 'top_rating' => (int) ($skill->top ?? 0), 'min_games' => $min,
                'tiers' => collect(array_keys(TriviaSkillRating::TIERS))->map(fn ($t) => ['tier' => $t, 'players' => $tiers[$t]['players'] ?? 0, 'avg_rating' => $tiers[$t]['avg_rating'] ?? 0])->all(),
                'applications_by_day' => $applications,
            ],
            'trivia' => ['ranked_players' => $triviaRanked, 'min_games' => $triviaMin],
            'stop' => ['players_with_stats' => (int) ($stop->total ?? 0), 'ranked_players' => (int) ($stop->ranked ?? 0), 'min_games' => $stopMin],
            'winners_week' => ['events' => (int) ($winners->events ?? 0), 'players' => (int) ($winners->players ?? 0)],
            'caches' => collect($cacheKeys)->map(fn ($label, $key) => ['name' => $label, 'cached' => Cache::has($key)])->values()->all(),
        ];
    }
}
