<?php

namespace App\Http\Controllers\Growth;

use App\Http\Controllers\Controller;
use App\Models\Achievement;
use App\Support\ShortCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Resultados del sistema de logros: cuántos jugadores desbloquea cada logro (rareza real), cuáles no los
 * alcanza nadie (requisito mal calibrado) y el XP repartido. Solo conteos: nunca identifica a jugadores.
 */
final class AchievementOutcomesController extends Controller
{
    /** GET /admin/achievements/overview?from=&to= */
    public function overview(Request $request) : JsonResponse
    {
        $data = $request->validate(['from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date|after_or_equal:from']);
        $to = ! empty($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();
        $from = ! empty($data['from']) ? Carbon::parse($data['from'])->startOfDay() : $to->copy()->subDays(29)->startOfDay();

        $payload = ShortCache::remember(
            'achievements:overview:' . $from->toDateString() . ':' . $to->toDateString(),
            120,
            fn () => $this->compute($from, $to),
        );

        return response()->json($payload);
    }

    public function page() : Response
    {
        return Inertia::render('Growth/AchievementOutcomes', ['title' => 'Logros']);
    }

    private function compute(Carbon $from, Carbon $to) : array
    {
        $players = (int) DB::table('game_participations')->distinct()->count('user_id');

        $perAchievement = DB::table('user_achievements')
            ->groupBy('achievement_id')
            ->selectRaw('achievement_id, COUNT(*) AS total, SUM(CASE WHEN unlocked_at BETWEEN ? AND ? THEN 1 ELSE 0 END) AS in_range', [$from, $to])
            ->get()->keyBy(fn ($r) => (string) $r->achievement_id);

        $rows = Achievement::orderBy('sort_order')->get()->map(function(Achievement $a) use ($perAchievement, $players) {
            $stat = $perAchievement->get((string) $a->id);
            $total = (int) ($stat->total ?? 0);

            return [
                'code' => $a->code,
                'name' => $a->name,
                'category' => $a->category,
                'xp_reward' => $a->xp_reward,
                'is_active' => $a->is_active,
                'is_hidden' => $a->is_hidden,
                'unlocked' => $total,
                'unlocked_in_range' => (int) ($stat->in_range ?? 0),
                'unlocked_pct' => $players > 0 ? round($total / $players * 100, 1) : null,
            ];
        })->all();

        $byDay = DB::table('user_achievements')->whereBetween('unlocked_at', [$from, $to])
            ->groupBy(DB::raw('DATE(unlocked_at)'))->orderBy(DB::raw('DATE(unlocked_at)'))
            ->get([DB::raw('DATE(unlocked_at) AS day'), DB::raw('COUNT(*) AS unlocked')])
            ->map(fn ($r) => ['day' => (string) $r->day, 'unlocked' => (int) $r->unlocked])->all();

        $xp = (int) DB::table('user_achievements')
            ->join('achievements', 'achievements.id', '=', 'user_achievements.achievement_id')
            ->whereBetween('user_achievements.unlocked_at', [$from, $to])->sum('achievements.xp_reward');

        return [
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'players' => $players,
            'totals' => [
                'defined' => count($rows),
                'unlocked_in_range' => (int) array_sum(array_column($rows, 'unlocked_in_range')),
                'xp_granted_in_range' => $xp,
                'users_with_any' => (int) DB::table('user_achievements')->distinct()->count('user_id'),
                'never_unlocked' => count(array_filter($rows, fn ($r) => $r['is_active'] && $r['unlocked'] === 0)),
                'unseen_backlog' => (int) DB::table('user_achievements')->where('is_seen', false)->count(),
            ],
            'achievements' => $rows,
            'by_day' => $byDay,
        ];
    }
}
