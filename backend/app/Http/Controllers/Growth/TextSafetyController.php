<?php

namespace App\Http\Controllers\Growth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\NormalizeFreeText;
use App\Rules\SafeUsername;
use App\Support\ShortCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Texto libre: cuántos usernames no cumplen la regla vigente, cuántas peticiones
 * tuvieron que limpiarse por día y los límites en uso. Solo conteos y los
 * `username` que el personal con users.view ya ve en el listado de usuarios.
 */
final class TextSafetyController extends Controller
{
    /** GET /admin/text-safety/overview */
    public function overview() : JsonResponse
    {
        return response()->json(ShortCache::remember('text_safety:overview', (int) config('text.overview_cache_seconds', 300), fn () => $this->compute()));
    }

    public function page() : Response
    {
        return Inertia::render('Growth/TextSafety', ['title' => 'Texto libre']);
    }

    private function compute() : array
    {
        // El patrón de PHP y el de MySQL coinciden: ASCII, 3–30, empieza por letra o número.
        $pattern = trim(SafeUsername::PATTERN, '/');
        $bad = DB::table('users')->whereNotNull('username')->whereRaw('username NOT REGEXP ?', [$pattern]);

        $total = (int) DB::table('users')->count();
        $nonCompliant = (int) (clone $bad)->count();
        $sample = (clone $bad)->orderByDesc('created_at')->limit((int) config('text.sample_size', 20))->pluck('username')->all();

        $days = [];
        for ($i = (int) config('text.overview_days', 14) - 1; $i >= 0; $i--) {
            $date = now()->subDays($i)->format('Y-m-d');
            $days[] = ['date' => $date, 'normalized' => (int) Cache::get(NormalizeFreeText::COUNTER_PREFIX . $date, 0)];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'usernames' => [
                'total' => $total,
                'non_compliant' => $nonCompliant,
                'non_compliant_pct' => $total > 0 ? round($nonCompliant / $total * 100, 2) : 0.0,
                'sample' => $sample,
            ],
            'normalized_by_day' => $days,
            'limits' => (array) config('text.max', []),
            'notification_data_string_max' => (int) config('text.notification_data_string_max', 500),
        ];
    }
}
