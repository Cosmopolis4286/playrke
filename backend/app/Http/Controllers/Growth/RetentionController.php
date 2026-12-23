<?php

namespace App\Http\Controllers\Growth;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Retención por cohorte semanal de registro (D1, D7, D30) y actividad diaria/semanal/mensual.
 * Actividad = día con login, compra, depósito, retiro o juego (tabla user_activity_days).
 */
final class RetentionController extends Controller
{
    private const DAYS = [1, 7, 30];

    public function page() : Response
    {
        return Inertia::render('Growth/Retention', ['title' => 'Retención']);
    }

    /** GET /admin/retention?from=&to= (rango de fechas de registro) */
    public function overview(Request $request) : JsonResponse
    {
        $data = $request->validate(['from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date|after_or_equal:from']);
        $to = ! empty($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();
        $from = ! empty($data['from']) ? Carbon::parse($data['from'])->startOfDay() : $to->copy()->subDays(89)->startOfDay();

        $select = ['YEARWEEK(u.created_at, 1) AS wk', 'MIN(DATE(u.created_at)) AS week_start', 'COUNT(*) AS size'];
        $joins = '';
        foreach (self::DAYS as $d) {
            $joins .= " LEFT JOIN user_activity_days a{$d} ON a{$d}.user_id = u.id AND a{$d}.activity_date = DATE_ADD(DATE(u.created_at), INTERVAL {$d} DAY)";
            $select[] = "COALESCE(SUM(DATE_ADD(DATE(u.created_at), INTERVAL {$d} DAY) <= CURDATE()), 0) AS elig{$d}";
            $select[] = "COALESCE(SUM(a{$d}.user_id IS NOT NULL), 0) AS ret{$d}";
        }

        $rows = DB::select('SELECT ' . implode(', ', $select) . " FROM users u {$joins}
            WHERE u.deleted_at IS NULL AND u.is_system_account = 0 AND u.created_at BETWEEN ? AND ?
            GROUP BY wk ORDER BY wk DESC LIMIT 26", [$from, $to]);

        $cohorts = array_map(function($r) {
            $out = ['week_start' => $r->week_start, 'size' => (int) $r->size];
            foreach (self::DAYS as $d) {
                $elig = (int) $r->{"elig{$d}"};
                $out["d{$d}"] = ['eligible' => $elig, 'retained' => (int) $r->{"ret{$d}"}, 'pct' => $elig > 0 ? round($r->{"ret{$d}"} / $elig * 100, 1) : null];
            }

            return $out;
        }, $rows);

        $totals = [];
        foreach (self::DAYS as $d) {
            $elig = array_sum(array_map(fn ($c) => $c["d{$d}"]['eligible'], $cohorts));
            $ret = array_sum(array_map(fn ($c) => $c["d{$d}"]['retained'], $cohorts));
            $totals["d{$d}"] = $elig > 0 ? round($ret / $elig * 100, 1) : null;
        }

        $today = now()->toDateString();
        $active = fn (int $days) => (int) DB::table('user_activity_days')
            ->whereBetween('activity_date', [now()->subDays($days)->toDateString(), $today])->distinct()->count('user_id');
        $dau = $active(1);
        $mau = $active(30);

        $series = DB::table('user_activity_days')->whereBetween('activity_date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('activity_date')->orderBy('activity_date')
            ->get(['activity_date', DB::raw('COUNT(*) as users')])
            ->map(fn ($r) => ['day' => (string) $r->activity_date, 'users' => (int) $r->users])->all();

        return response()->json([
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'totals' => $totals,
            'cohorts' => $cohorts,
            'activity' => [
                'dau' => $dau, 'wau' => $active(7), 'mau' => $mau,
                'stickiness_pct' => $mau > 0 ? round($dau / $mau * 100, 1) : null,
                'first_day' => DB::table('user_activity_days')->min('activity_date'),
                'by_day' => $series,
            ],
        ]);
    }
}
