<?php

namespace App\Http\Controllers\Growth;

use App\Http\Controllers\Controller;
use App\Models\WalletDailySnapshot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Pasivo de billeteras: lo que la plataforma debe a los jugadores, día a día y por moneda. */
final class WalletLiabilityController extends Controller
{
    public function page() : Response
    {
        return Inertia::render('Growth/WalletLiability', ['title' => 'Pasivo de billeteras']);
    }

    /** GET /admin/wallets/liability?from=&to= */
    public function overview(Request $request) : JsonResponse
    {
        $data = $request->validate(['from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date|after_or_equal:from']);
        $to = ! empty($data['to']) ? Carbon::parse($data['to']) : now();
        $from = ! empty($data['from']) ? Carbon::parse($data['from']) : $to->copy()->subDays(29);

        $currencies = DB::table('currencies')->pluck('iso_code', 'id');
        $rows = WalletDailySnapshot::whereBetween('snapshot_date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('snapshot_date')->get();

        $series = $rows->groupBy('currency_id')->map(function($items, $currencyId) use ($currencies) {
            $first = $items->first();
            $last = $items->last();

            return [
                'currency' => $currencies[$currencyId] ?? (string) $currencyId,
                'latest' => [
                    'date' => $last->snapshot_date->toDateString(),
                    'wallets' => $last->wallets_count,
                    'wallets_with_balance' => $last->wallets_with_balance,
                    'balance' => $last->total_balance,
                    'bonus' => $last->total_bonus,
                    'pending_debt' => $last->total_pending_debt,
                    'held' => $last->total_held,
                ],
                'change' => round($last->total_balance - $first->total_balance, 2),
                'change_pct' => $first->total_balance > 0 ? round(($last->total_balance - $first->total_balance) / $first->total_balance * 100, 1) : null,
                'days' => $items->map(fn ($s) => [
                    'date' => $s->snapshot_date->toDateString(), 'balance' => $s->total_balance,
                    'bonus' => $s->total_bonus, 'held' => $s->total_held, 'wallets_with_balance' => $s->wallets_with_balance,
                ])->values()->all(),
            ];
        })->values()->all();

        return response()->json([
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'series' => $series,
        ]);
    }
}
