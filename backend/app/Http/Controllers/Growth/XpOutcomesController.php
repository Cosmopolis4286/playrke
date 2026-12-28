<?php

namespace App\Http\Controllers\Growth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\XpTransaction;
use App\Support\ShortCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Niveles y XP: distribución de jugadores por nivel, XP repartido por origen y día, e historial por jugador. */
final class XpOutcomesController extends Controller
{
    /** GET /admin/xp/history?username= — últimos movimientos de un jugador. */
    public function history(Request $request) : JsonResponse
    {
        $data = $request->validate(['username' => 'required|string|max:60']);
        $user = User::where('username', $data['username'])->first(['id', 'username']);

        if (! $user) {
            return response()->json(['message' => 'Jugador no encontrado.'], 404);
        }

        $level = DB::table('user_levels')->where('user_id', $user->id)->first(['current_level', 'total_xp']);
        $rows = XpTransaction::where('user_id', $user->id)->orderByDesc('created_at')->orderByDesc('id')->limit(100)
            ->get(['amount', 'source', 'reason', 'total_after', 'level_after', 'created_at'])
            ->map(fn (XpTransaction $t) => [
                'amount' => $t->amount, 'source' => $t->source, 'reason' => $t->reason,
                'total_after' => $t->total_after, 'level_after' => $t->level_after, 'at' => $t->created_at?->toIso8601String(),
            ])->all();

        return response()->json([
            'username' => $user->username,
            'level' => (int) ($level->current_level ?? 1),
            'total_xp' => (int) ($level->total_xp ?? 0),
            'transactions' => $rows,
        ]);
    }

    /** GET /admin/xp/overview?from=&to= */
    public function overview(Request $request) : JsonResponse
    {
        $data = $request->validate(['from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date|after_or_equal:from']);
        $to = ! empty($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();
        $from = ! empty($data['from']) ? Carbon::parse($data['from'])->startOfDay() : $to->copy()->subDays(29)->startOfDay();

        return response()->json(ShortCache::remember(
            'xp:overview:' . $from->toDateString() . ':' . $to->toDateString(),
            (int) config('levels.overview_cache_seconds', 120),
            fn () => $this->compute($from, $to),
        ));
    }

    public function page() : Response
    {
        return Inertia::render('Growth/XpOutcomes', ['title' => 'Niveles y XP']);
    }

    private function compute(Carbon $from, Carbon $to) : array
    {
        $levels = DB::table('user_levels')->groupBy('current_level')->orderBy('current_level')
            ->get([DB::raw('current_level AS level'), DB::raw('COUNT(*) AS players')])
            ->map(fn ($r) => ['level' => (int) $r->level, 'players' => (int) $r->players])->all();

        $bySource = DB::table('xp_transactions')->whereBetween('created_at', [$from, $to])->groupBy('source')
            ->selectRaw('source, SUM(CASE WHEN amount > 0 THEN amount ELSE 0 END) AS granted, SUM(CASE WHEN amount < 0 THEN -amount ELSE 0 END) AS reverted, COUNT(*) AS movements')
            ->get()->map(fn ($r) => ['source' => $r->source, 'granted' => (int) $r->granted, 'reverted' => (int) $r->reverted, 'movements' => (int) $r->movements])->all();

        $byDay = DB::table('xp_transactions')->whereBetween('created_at', [$from, $to])->where('amount', '>', 0)
            ->groupBy(DB::raw('DATE(created_at)'))->orderBy(DB::raw('DATE(created_at)'))
            ->get([DB::raw('DATE(created_at) AS day'), DB::raw('SUM(amount) AS xp')])
            ->map(fn ($r) => ['day' => (string) $r->day, 'xp' => (int) $r->xp])->all();

        $top = DB::table('xp_transactions')->join('users', 'users.id', '=', 'xp_transactions.user_id')
            ->whereBetween('xp_transactions.created_at', [$from, $to])->where('amount', '>', 0)
            ->orderByDesc('amount')->limit(10)
            ->get(['users.username', 'amount', 'source', 'reason', 'xp_transactions.created_at'])
            ->map(fn ($r) => ['username' => $r->username, 'amount' => (int) $r->amount, 'source' => $r->source, 'reason' => $r->reason, 'at' => (string) $r->created_at])->all();

        return [
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'totals' => [
                'players_with_level' => (int) array_sum(array_column($levels, 'players')),
                'xp_granted' => (int) array_sum(array_column($bySource, 'granted')),
                'xp_reverted' => (int) array_sum(array_column($bySource, 'reverted')),
                'max_level_reached' => $levels ? max(array_column($levels, 'level')) : 1,
            ],
            'levels' => $levels,
            'by_source' => $bySource,
            'by_day' => $byDay,
            'top_grants' => $top,
        ];
    }
}
