<?php

namespace App\Http\Controllers\Growth;

use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Services\Game\BingoStartStats;
use App\Http\Controllers\Controller;
use App\Support\ShortCache;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

/** Sorteos en vivo: retraso real de inicio por día y capacidad de workers frente a las salas en curso y próximas. Solo números. */
final class BingoLiveOpsController extends Controller
{
    private const DAYS = 14;

    /** GET /admin/bingo-live-ops/overview */
    public function overview() : JsonResponse
    {
        return response()->json(ShortCache::remember('bingo:live-ops', 15, fn () => $this->compute()));
    }

    public function page() : Response
    {
        return Inertia::render('Growth/BingoLiveOps', ['title' => 'Sorteos en vivo']);
    }

    private function compute() : array
    {
        $days = [];
        for ($i = self::DAYS - 1; $i >= 0; $i--) {
            $date = now()->subDays($i)->format('Y-m-d');
            $starts = BingoStartStats::get('starts', $date);
            $days[] = [
                'date' => $date,
                'starts' => $starts,
                'avg_delay_seconds' => $starts > 0 ? round(BingoStartStats::get('delay_sum', $date) / $starts, 1) : null,
                'max_delay_seconds' => BingoStartStats::get('delay_max', $date),
                'over_15s' => BingoStartStats::get('over_15s', $date),
                'over_60s' => BingoStartStats::get('over_60s', $date),
                'sale_replays' => \App\Domains\Games\Bingo\Services\Card\Generate\BingoSaleIdempotency::replays($date),
            ];
        }

        $now = time();
        $live = BingoRoom::query()->whereHas('status', fn ($q) => $q->where('code', 'IN_PROGRESS'))->count();
        $soon = BingoRoom::query()
            ->whereHas('status', fn ($q) => $q->where('code', 'ACTIVE'))
            ->whereHas('config', fn ($q) => $q->whereNotNull('unix_date')->whereBetween('unix_date', [$now, $now + 900]))
            ->count();
        $workers = (int) config('bingo.draw_workers', 3);

        return [
            'generated_at' => now()->toIso8601String(),
            'by_day' => $days,
            'now' => [
                'live_rooms' => $live,
                'starting_in_15_min' => $soon,
                'draw_workers' => $workers,
                'draw_mode' => (string) config('bingo.draw_mode', 'worker'),
                'at_risk' => ($live + $soon) > $workers,
            ],
            'alert_after_seconds' => (int) config('bingo.start_delay_alert_seconds', 30),
        ];
    }
}
