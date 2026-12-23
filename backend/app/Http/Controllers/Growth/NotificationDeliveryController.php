<?php

namespace App\Http\Controllers\Growth;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Notificaciones: cuántas se envían por tipo, cuántas se leen y cuánto tardan en leerse. */
final class NotificationDeliveryController extends Controller
{
    public function page() : Response
    {
        return Inertia::render('Growth/NotificationDelivery', ['title' => 'Notificaciones']);
    }

    /** GET /admin/notifications/stats?from=&to= */
    public function overview(Request $request) : JsonResponse
    {
        $data = $request->validate(['from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date|after_or_equal:from']);
        $to = ! empty($data['to']) ? Carbon::parse($data['to']) : now();
        $from = ! empty($data['from']) ? Carbon::parse($data['from']) : $to->copy()->subDays(29);
        $range = [$from->toDateString(), $to->toDateString()];

        $shape = fn ($sent, $read, $minutes) => [
            'sent' => (int) $sent,
            'read' => (int) $read,
            'unread' => max(0, (int) $sent - (int) $read),
            'read_pct' => $sent > 0 ? round($read / $sent * 100, 1) : null,
            'avg_minutes_to_read' => $read > 0 ? round($minutes / $read, 1) : null,
        ];

        $byType = DB::table('notification_daily_stats')->whereBetween('stat_date', $range)->groupBy('type')
            ->orderByDesc(DB::raw('SUM(sent)'))
            ->get(['type', DB::raw('SUM(sent) as sent'), DB::raw('SUM(read_count) as r'), DB::raw('SUM(read_minutes_sum) as m')])
            ->map(fn ($r) => ['type' => $r->type] + $shape($r->sent, $r->r, $r->m))->all();

        $byDay = DB::table('notification_daily_stats')->whereBetween('stat_date', $range)->groupBy('stat_date')->orderBy('stat_date')
            ->get(['stat_date', DB::raw('SUM(sent) as sent'), DB::raw('SUM(read_count) as r')])
            ->map(fn ($r) => ['day' => (string) $r->stat_date, 'sent' => (int) $r->sent, 'read' => (int) $r->r])->all();

        $t = DB::table('notification_daily_stats')->whereBetween('stat_date', $range)
            ->first([DB::raw('COALESCE(SUM(sent), 0) as sent'), DB::raw('COALESCE(SUM(read_count), 0) as r'), DB::raw('COALESCE(SUM(read_minutes_sum), 0) as m')]);

        return response()->json([
            'range' => ['from' => $range[0], 'to' => $range[1]],
            'totals' => $shape($t->sent, $t->r, $t->m),
            'by_type' => $byType,
            'by_day' => $byDay,
            'first_day' => DB::table('notification_daily_stats')->min('stat_date'),
        ]);
    }
}
