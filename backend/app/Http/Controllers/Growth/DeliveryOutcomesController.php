<?php

namespace App\Http\Controllers\Growth;

use App\Console\Commands\DeliveryPruneCommand;
use App\Http\Controllers\Controller;
use App\Services\Push\WebPushGateway;
use App\Support\ShortCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Entregas de correo y push: enviados/fallidos por tipo, jobs fallidos y estado de la configuración. Solo conteos. */
final class DeliveryOutcomesController extends Controller
{
    /** GET /admin/delivery/overview */
    public function overview(WebPushGateway $gateway) : JsonResponse
    {
        return response()->json(ShortCache::remember('delivery:overview', (int) config('delivery.overview_cache_seconds', 60), fn () => $this->compute($gateway)));
    }

    public function page() : Response
    {
        return Inertia::render('Growth/DeliveryOutcomes', ['title' => 'Entregas']);
    }

    private function compute(WebPushGateway $gateway) : array
    {
        $since = now()->subDays(30);
        $rows = DB::table('delivery_logs')->where('created_at', '>=', $since)->groupBy('channel', 'type', 'status')
            ->get(['channel', 'type', 'status', DB::raw('COUNT(*) AS n')]);

        $byType = [];
        foreach ($rows as $r) {
            $key = $r->channel . '|' . $r->type;
            $byType[$key] ??= ['channel' => $r->channel, 'type' => $r->type, 'sent' => 0, 'failed' => 0, 'expired' => 0];
            $byType[$key][$r->status] = (int) $r->n;
        }
        $byType = collect($byType)->map(function($row) {
            $attempts = $row['sent'] + $row['failed'];
            $row['delivery_pct'] = $attempts > 0 ? round($row['sent'] / $attempts * 100, 1) : null;

            return $row;
        })->sortBy([['channel', 'asc'], ['type', 'asc']])->values()->all();

        $domains = DB::table('delivery_logs')->where('created_at', '>=', $since)->where('channel', 'mail')->where('status', 'sent')->whereNotNull('recipient_domain')
            ->groupBy('recipient_domain')->orderByDesc(DB::raw('COUNT(*)'))->limit(10)
            ->get(['recipient_domain', DB::raw('COUNT(*) AS n')])->map(fn ($r) => ['domain' => $r->recipient_domain, 'sent' => (int) $r->n])->all();

        $byDay = DB::table('delivery_logs')->where('created_at', '>=', $since)->where('channel', 'mail')
            ->groupBy(DB::raw('DATE(created_at)'))->orderBy(DB::raw('DATE(created_at)'))
            ->get([DB::raw('DATE(created_at) AS day'), DB::raw("SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) AS sent"), DB::raw("SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed")])
            ->map(fn ($r) => ['day' => (string) $r->day, 'sent' => (int) $r->sent, 'failed' => (int) $r->failed])->all();

        return [
            'by_type' => $byType,
            'mail_by_day' => $byDay,
            'top_domains' => $domains,
            'push' => [
                'configured' => $gateway->configured(),
                'subscriptions' => (int) DB::table('push_subscriptions')->count(),
                'users' => (int) DB::table('push_subscriptions')->distinct()->count('user_id'),
            ],
            'queue' => [
                'failed_jobs' => (int) DB::table('failed_jobs')->count(),
                'oldest_failed_at' => DB::table('failed_jobs')->min('failed_at'),
                'pending_jobs' => (int) DB::table('jobs')->count(),
                'failed_alert_threshold' => (int) config('delivery.failed_jobs_alert', 20),
            ],
            'config' => [
                'mailer' => (string) config('mail.default'),
                'warnings' => DeliveryPruneCommand::configurationWarnings(),
            ],
        ];
    }
}
