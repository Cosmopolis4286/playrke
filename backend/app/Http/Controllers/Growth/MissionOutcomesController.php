<?php

namespace App\Http\Controllers\Growth;

use App\Http\Controllers\Controller;
use App\Models\DailyMission;
use App\Support\ShortCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Resultados de las misiones diarias: cuántos jugadores las empiezan y las completan, cuánto tardan y el XP
 * repartido. Solo conteos, sin identificar jugadores.
 */
final class MissionOutcomesController extends Controller
{
    /** GET /admin/missions/overview?from=&to= */
    public function overview(Request $request) : JsonResponse
    {
        $data = $request->validate(['from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date|after_or_equal:from']);
        $to = ! empty($data['to']) ? Carbon::parse($data['to'])->startOfDay() : now()->startOfDay();
        $from = ! empty($data['from']) ? Carbon::parse($data['from'])->startOfDay() : $to->copy()->subDays(29);

        return response()->json(ShortCache::remember(
            'missions:overview:' . $from->toDateString() . ':' . $to->toDateString(),
            (int) config('missions.overview_cache_seconds', 120),
            fn () => $this->compute($from, $to),
        ));
    }

    public function page() : Response
    {
        return Inertia::render('Growth/MissionOutcomes', ['title' => 'Misiones diarias']);
    }

    private function compute(Carbon $from, Carbon $to) : array
    {
        $stats = DB::table('user_daily_mission_progress')
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('daily_mission_id')
            ->selectRaw('daily_mission_id, COUNT(*) AS started, SUM(CASE WHEN completed_at IS NOT NULL THEN 1 ELSE 0 END) AS completed, COUNT(DISTINCT user_id) AS users')
            ->get()->keyBy(fn ($r) => (string) $r->daily_mission_id);

        $avgMinutes = DB::table('user_daily_mission_progress')
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->whereNotNull('completed_at')
            ->groupBy('daily_mission_id')
            ->selectRaw('daily_mission_id, AVG(TIMESTAMPDIFF(MINUTE, created_at, completed_at)) AS minutes')
            ->pluck('minutes', 'daily_mission_id');

        $missions = DailyMission::orderBy('sort_order')->get()->map(function(DailyMission $m) use ($stats, $avgMinutes) {
            $s = $stats->get((string) $m->id);
            $started = (int) ($s->started ?? 0);
            $completed = (int) ($s->completed ?? 0);

            return [
                'code' => $m->code,
                'name' => $m->name,
                'requirement_type' => $m->requirement_type,
                'target' => $m->target,
                'xp_reward' => $m->xp_reward,
                'is_active' => $m->is_active,
                'started' => $started,
                'completed' => $completed,
                'completion_pct' => $started > 0 ? round($completed / $started * 100, 1) : null,
                'players' => (int) ($s->users ?? 0),
                'avg_minutes_to_complete' => isset($avgMinutes[$m->id]) ? round((float) $avgMinutes[$m->id], 1) : null,
                // XP según la configuración actual (si se cambió durante el rango es una estimación).
                'xp_granted' => $completed * $m->xp_reward,
            ];
        })->all();

        $byDay = DB::table('user_daily_mission_progress')
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('date')->orderBy('date')
            ->selectRaw('date, COUNT(*) AS started, SUM(CASE WHEN completed_at IS NOT NULL THEN 1 ELSE 0 END) AS completed')
            ->get()->map(fn ($r) => ['day' => (string) $r->date, 'started' => (int) $r->started, 'completed' => (int) $r->completed])->all();

        return [
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'totals' => [
                'completed' => (int) array_sum(array_column($missions, 'completed')),
                'xp_granted' => (int) array_sum(array_column($missions, 'xp_granted')),
                'players' => (int) DB::table('user_daily_mission_progress')
                    ->whereBetween('date', [$from->toDateString(), $to->toDateString()])->distinct()->count('user_id'),
            ],
            'missions' => $missions,
            'by_day' => $byDay,
        ];
    }
}
