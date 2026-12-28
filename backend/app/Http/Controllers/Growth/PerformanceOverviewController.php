<?php

namespace App\Http\Controllers\Growth;

use App\Http\Controllers\Controller;
use App\Support\Cache\CacheStats;
use App\Support\ShortCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Redis;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/** Caché y rendimiento: aciertos de caché (muestreados), reservas servidas, fallos de fuentes externas y memoria de Redis. Solo números. */
final class PerformanceOverviewController extends Controller
{
    /** GET /admin/performance/overview */
    public function overview() : JsonResponse
    {
        return response()->json(ShortCache::remember('performance:overview', (int) config('performance.overview_cache_seconds', 30), fn () => $this->compute()));
    }

    public function page() : Response
    {
        return Inertia::render('Growth/PerformanceOverview', ['title' => 'Rendimiento']);
    }

    private function compute() : array
    {
        $days = [];
        for ($i = (int) config('performance.overview_days', 14) - 1; $i >= 0; $i--) {
            $date = now()->subDays($i)->format('Y-m-d');
            $row = ['date' => $date];
            foreach (CacheStats::KINDS as $kind) {
                $row[$kind] = CacheStats::get($kind, $date);
            }
            $total = $row['hits'] + $row['misses'];
            $row['hit_rate'] = $total > 0 ? round($row['hits'] * 100 / $total, 1) : null;
            $days[] = $row;
        }

        $sum = fn (string $k) => (int) collect($days)->sum($k);
        $hits = $sum('hits');
        $misses = $sum('misses');

        return [
            'generated_at' => now()->toIso8601String(),
            'by_day' => $days,
            'totals' => [
                'hits' => $hits, 'misses' => $misses,
                'hit_rate' => ($hits + $misses) > 0 ? round($hits * 100 / ($hits + $misses), 1) : null,
                'stale_served' => $sum('stale_served'), 'external_failures' => $sum('external_failures'),
            ],
            'redis' => ['default' => $this->redisMemory('default'), 'cache' => $this->redisMemory('cache')],
            'config' => [
                'badge_seconds' => (int) config('performance.badge_cache_seconds'),
                'fail_backoff_seconds' => (int) config('performance.external_fail_backoff_seconds'),
                'sample_every' => (int) config('performance.cache_sample_every'),
                'warn_percent' => (int) config('performance.redis_memory_warn_percent'),
                'separate_cache_instance' => config('database.redis.cache.host') !== config('database.redis.default.host'),
            ],
        ];
    }

    /** @return array{used_mb: float, max_mb: ?float, percent: ?float, keys: ?int}|null */
    private function redisMemory(string $connection) : ?array
    {
        try {
            $redis = Redis::connection($connection);
            $info = $redis->info();
            $info = $info['Memory'] ?? $info;
            $used = (float) ($info['used_memory'] ?? 0);
            $max = (float) ($info['maxmemory'] ?? 0);

            return [
                'used_mb' => round($used / 1048576, 1),
                'max_mb' => $max > 0 ? round($max / 1048576, 1) : null,
                'percent' => $max > 0 ? round($used * 100 / $max, 1) : null,
                'keys' => (int) $redis->dbsize(),
            ];
        } catch (Throwable) {
            return null;
        }
    }
}
