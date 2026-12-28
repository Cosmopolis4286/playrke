<?php

namespace App\Http\Controllers\Growth;

use App\Http\Controllers\Controller;
use App\Support\Search\SearchStats;
use App\Support\ShortCache;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

/** Búsqueda y filtros: búsquedas lentas, bloqueadas por frecuencia, per_page topados y filtros descartados por día. Solo números. */
final class SearchOverviewController extends Controller
{
    /** GET /admin/search/overview */
    public function overview() : JsonResponse
    {
        return response()->json(ShortCache::remember('search:overview', (int) config('search.overview_cache_seconds', 120), fn () => $this->compute()));
    }

    public function page() : Response
    {
        return Inertia::render('Growth/SearchOverview', ['title' => 'Búsquedas']);
    }

    private function compute() : array
    {
        $days = [];
        for ($i = (int) config('search.overview_days', 14) - 1; $i >= 0; $i--) {
            $date = now()->subDays($i)->format('Y-m-d');
            $row = ['date' => $date];
            foreach (SearchStats::KINDS as $kind) {
                $row[$kind] = SearchStats::get($kind, $date);
            }
            $days[] = $row;
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'by_day' => $days,
            'totals' => collect(SearchStats::KINDS)->mapWithKeys(fn ($k) => [$k => (int) collect($days)->sum($k)])->all(),
            'config' => [
                'mode' => config('search.contains') ? 'contiene' : 'prefijo',
                'min_length' => (int) config('search.min_length'), 'max_length' => (int) config('search.max_length'),
                'max_per_page' => (int) config('search.max_per_page'), 'per_minute' => (int) config('search.per_minute'),
                'slow_ms' => (int) config('search.slow_ms'),
            ],
        ];
    }
}
