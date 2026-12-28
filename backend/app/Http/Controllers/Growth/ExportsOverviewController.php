<?php

namespace App\Http\Controllers\Growth;

use App\Http\Controllers\Controller;
use App\Models\ExportLog;
use App\Support\Exports\CsvExport;
use App\Support\ShortCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Exportaciones: por tipo (cantidad, filas, duración, cortadas, fallidas), por persona y las últimas. Sin datos
 * exportados ni valores de filtros: solo quién, qué, cuánto y cuándo. Permiso audit.view (es un registro de accesos).
 */
final class ExportsOverviewController extends Controller
{
    /** GET /admin/exports/overview */
    public function overview() : JsonResponse
    {
        return response()->json(ShortCache::remember('exports:overview', (int) config('exports.overview_cache_seconds', 60), fn () => $this->compute()));
    }

    public function page() : Response
    {
        return Inertia::render('Growth/ExportsOverview', ['title' => 'Exportaciones']);
    }

    private function compute() : array
    {
        $since = now()->subDays(30);

        $byType = DB::table('export_logs')->where('created_at', '>=', $since)->groupBy('type', 'format')
            ->get(['type', 'format', DB::raw('COUNT(*) AS n'), DB::raw('SUM(row_count) AS total_rows'), DB::raw('AVG(duration_ms) AS avg_ms'), DB::raw('MAX(duration_ms) AS max_ms'),
                DB::raw("SUM(status = 'truncated') AS truncated"), DB::raw("SUM(status = 'failed') AS failed"), DB::raw("SUM(status = 'queued' OR status = 'running') AS pending")])
            ->map(fn ($r) => ['type' => $r->type, 'format' => $r->format, 'exports' => (int) $r->n, 'rows' => (int) $r->total_rows, 'avg_ms' => (int) round((float) $r->avg_ms), 'max_ms' => (int) $r->max_ms,
                'truncated' => (int) $r->truncated, 'failed' => (int) $r->failed, 'pending' => (int) $r->pending])
            ->sortByDesc('exports')->values()->all();

        $byUser = DB::table('export_logs')->join('users', 'users.id', '=', 'export_logs.user_id')->where('export_logs.created_at', '>=', $since)
            ->groupBy('users.username')->orderByDesc(DB::raw('COUNT(*)'))->limit(10)
            ->get(['users.username', DB::raw('COUNT(*) AS n'), DB::raw('SUM(export_logs.row_count) AS total_rows')])
            ->map(fn ($r) => ['username' => $r->username, 'exports' => (int) $r->n, 'rows' => (int) $r->total_rows])->all();

        $recent = ExportLog::query()->with('user:id,username')->orderByDesc('id')->limit((int) config('exports.recent', 50))->get()
            ->map(fn (ExportLog $l) => ['at' => $l->created_at?->toIso8601String(), 'username' => $l->user?->username, 'type' => $l->type, 'format' => $l->format,
                'status' => $l->status, 'rows' => (int) $l->row_count, 'duration_ms' => (int) $l->duration_ms, 'filters' => $l->filter_keys ?? []])->all();

        $throttled = [];
        for ($i = 6; $i >= 0; $i--) {
            $date = now()->subDays($i)->format('Y-m-d');
            $throttled[] = ['date' => $date, 'blocked' => (int) Cache::get(CsvExport::THROTTLED_COUNTER . $date, 0)];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'by_type' => $byType,
            'by_user' => $byUser,
            'recent' => $recent,
            'throttled_by_day' => $throttled,
            'limits' => [
                'per_minute' => (int) config('exports.per_minute'), 'per_hour' => (int) config('exports.per_hour'),
                'max_rows' => (int) config('exports.max_rows'), 'sync_max_rows' => (int) config('exports.sync_max_rows'),
            ],
        ];
    }
}
