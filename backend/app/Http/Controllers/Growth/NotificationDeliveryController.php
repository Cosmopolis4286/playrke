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

        $tg = DB::table('notification_daily_stats')->whereBetween('stat_date', $range)
            ->first([DB::raw('COALESCE(SUM(telegram_sent), 0) as s'), DB::raw('COALESCE(SUM(telegram_failed), 0) as f'), DB::raw('COALESCE(SUM(telegram_blocked), 0) as b')]);
        $attempts = (int) $tg->s + (int) $tg->f + (int) $tg->b;
        $totalUsers = DB::table('users')->count();
        $linked = DB::table('telegram_links')->count();
        $telegram = [
            'linked_users' => $linked,
            'link_pct' => $totalUsers > 0 ? round($linked / $totalUsers * 100, 1) : null,
            'enabled_users' => DB::table('telegram_links')->where('enabled', true)->whereNull('blocked_at')->count(),
            'blocked_users' => DB::table('telegram_links')->whereNotNull('blocked_at')->count(),
            'sent' => (int) $tg->s, 'failed' => (int) $tg->f, 'blocked' => (int) $tg->b,
            'delivery_pct' => $attempts > 0 ? round($tg->s / $attempts * 100, 1) : null,
            'by_type' => DB::table('notification_daily_stats')->whereBetween('stat_date', $range)->groupBy('type')
                ->havingRaw('SUM(telegram_sent) + SUM(telegram_failed) + SUM(telegram_blocked) > 0')
                ->get(['type', DB::raw('SUM(telegram_sent) as s'), DB::raw('SUM(telegram_failed) as f'), DB::raw('SUM(telegram_blocked) as b')])
                ->map(fn ($r) => ['type' => $r->type, 'sent' => (int) $r->s, 'failed' => (int) $r->f, 'blocked' => (int) $r->b])->all(),
        ];

        // Estado actual de la tabla (no depende del rango): no leídas acumuladas y silenciadas por tipo.
        $backlog = [
            'unread_total' => (int) DB::table('notifications')->where('is_read', false)->count(),
            'unread_older_30d' => (int) DB::table('notifications')->where('is_read', false)->where('created_at', '<', now()->subDays(30))->count(),
            'muted_by_type' => DB::table('notification_muted_types')->groupBy('type')->orderByDesc(DB::raw('COUNT(*)'))
                ->get(['type', DB::raw('COUNT(*) as users')])
                ->map(fn ($r) => ['type' => $r->type, 'users' => (int) $r->users])->all(),
        ];

        return response()->json([
            'range' => ['from' => $range[0], 'to' => $range[1]],
            'telegram' => $telegram,
            'backlog' => $backlog,
            'totals' => $shape($t->sent, $t->r, $t->m),
            'by_type' => $byType,
            'by_day' => $byDay,
            'first_day' => DB::table('notification_daily_stats')->min('stat_date'),
        ]);
    }

    public function page() : Response
    {
        return Inertia::render('Growth/NotificationDelivery', ['title' => 'Notificaciones']);
    }
}
