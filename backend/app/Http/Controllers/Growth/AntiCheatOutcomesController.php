<?php

namespace App\Http\Controllers\Growth;

use App\Enums\Games\Common\AntiCheatSignalType;
use App\Http\Controllers\Controller;
use App\Models\AntiCheat\UserSuspension;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Anti-trampa: señales por tipo y juego, suspensiones y qué tan acertadas fueron (falsos positivos). */
final class AntiCheatOutcomesController extends Controller
{
    /** GET /admin/anticheat/outcomes?from=&to= */
    public function overview(Request $request) : JsonResponse
    {
        $data = $request->validate(['from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date|after_or_equal:from']);
        $to = ! empty($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();
        $from = ! empty($data['from']) ? Carbon::parse($data['from'])->startOfDay() : $to->copy()->subDays(29)->startOfDay();

        $flags = fn () => DB::table('anti_cheat_flags')->whereBetween('created_at', [$from, $to]);
        $labels = collect(AntiCheatSignalType::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()]);

        $byType = $flags()->groupBy('signal_type')->orderByDesc(DB::raw('COUNT(*)'))->orderBy('signal_type')
            ->get(['signal_type', DB::raw('COUNT(*) as flags'), DB::raw('COUNT(DISTINCT user_id) as users'), DB::raw('COALESCE(SUM(triggered_suspension), 0) as suspensions')])
            ->map(fn ($r) => [
                'signal' => $r->signal_type, 'label' => $labels[$r->signal_type] ?? $r->signal_type,
                'flags' => (int) $r->flags, 'users' => (int) $r->users, 'suspensions' => (int) $r->suspensions,
            ])->all();
        $byGame = $flags()->groupBy('game_slug')->orderByDesc(DB::raw('COUNT(*)'))->orderBy('game_slug')
            ->get(['game_slug', DB::raw('COUNT(*) as flags'), DB::raw('COUNT(DISTINCT user_id) as users')])
            ->map(fn ($r) => ['game' => $r->game_slug, 'flags' => (int) $r->flags, 'users' => (int) $r->users])->all();

        $susp = fn () => DB::table('user_suspensions')->whereBetween('created_at', [$from, $to]);
        $byOrigin = $susp()->groupBy('origin')->pluck(DB::raw('COUNT(*)'), 'origin')->map(fn ($v) => (int) $v)->all();
        $outcomeCounts = $susp()->whereNotNull('resolved_at')->groupBy('outcome')->pluck(DB::raw('COUNT(*)'), 'outcome');
        $confirmed = (int) ($outcomeCounts['confirmed'] ?? 0);
        $falsePos = (int) ($outcomeCounts['false_positive'] ?? 0);
        $avgHours = $susp()->whereNotNull('resolved_at')->value(DB::raw('AVG(TIMESTAMPDIFF(MINUTE, created_at, resolved_at))'));

        $outcomes = collect(UserSuspension::OUTCOMES)->map(fn ($label, $code) => [
            'code' => $code, 'label' => $label, 'count' => (int) ($outcomeCounts[$code] ?? 0),
        ])->values()->all();
        $noOutcome = (int) ($outcomeCounts[''] ?? 0) + (int) ($outcomeCounts[null] ?? 0);
        if ($noOutcome > 0) {
            $outcomes[] = ['code' => 'unknown', 'label' => 'Sin clasificar', 'count' => $noOutcome];
        }

        return response()->json([
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'flags' => [
                'total' => (int) $flags()->count(), 'users' => (int) $flags()->distinct()->count('user_id'),
                'triggered_suspension' => (int) $flags()->where('triggered_suspension', 1)->count(),
                'by_signal' => $byType, 'by_game' => $byGame,
            ],
            'suspensions' => [
                'created' => (int) $susp()->count(),
                'active_now' => (int) DB::table('user_suspensions')->whereNull('resolved_at')->count(),
                'by_origin' => $byOrigin,
                'resolved' => (int) $susp()->whereNotNull('resolved_at')->count(),
                'avg_hours_to_resolve' => $avgHours !== null ? round((float) $avgHours / 60, 1) : null,
                'outcomes' => $outcomes,
                'false_positive_pct' => ($confirmed + $falsePos) > 0 ? round($falsePos / ($confirmed + $falsePos) * 100, 1) : null,
            ],
        ]);
    }
}
