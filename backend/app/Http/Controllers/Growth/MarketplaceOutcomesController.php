<?php

namespace App\Http\Controllers\Growth;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Marketplace: de la publicación a la venta, disputas y comisiones cobradas. */
final class MarketplaceOutcomesController extends Controller
{
    /** GET /admin/marketplace/outcomes?from=&to= */
    public function overview(Request $request) : JsonResponse
    {
        $data = $request->validate(['from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date|after_or_equal:from']);
        $to = ! empty($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();
        $from = ! empty($data['from']) ? Carbon::parse($data['from'])->startOfDay() : $to->copy()->subDays(29)->startOfDay();

        $listings = DB::table('marketplace_listings')->whereBetween('created_at', [$from, $to])->groupBy('status')->pluck(DB::raw('COUNT(*)'), 'status');
        $created = (int) $listings->sum();
        $sold = (int) ($listings['SOLD'] ?? 0);
        $avgSell = DB::table('marketplace_listings')->whereBetween('created_at', [$from, $to])->where('status', 'SOLD')
            ->value(DB::raw('AVG(TIMESTAMPDIFF(MINUTE, created_at, updated_at))'));

        $orders = DB::table('marketplace_orders')->whereBetween('created_at', [$from, $to])->groupBy('status')->pluck(DB::raw('COUNT(*)'), 'status');

        $currencies = DB::table('currencies')->pluck('iso_code', 'id');
        $volume = DB::table('escrows')->whereBetween('created_at', [$from, $to])->where('status', 'RELEASED')->groupBy('currency_id')
            ->get(['currency_id', DB::raw('COUNT(*) as trades'), DB::raw('SUM(amount) as volume'), DB::raw('SUM(fee_amount) as fees')])
            ->map(fn ($r) => [
                'currency' => $currencies[$r->currency_id] ?? (string) $r->currency_id,
                'trades' => (int) $r->trades, 'volume' => round((float) $r->volume, 2), 'fees' => round((float) $r->fees, 2),
            ])->all();

        $escrows = DB::table('escrows')->whereBetween('created_at', [$from, $to])->groupBy('status')->pluck(DB::raw('COUNT(*)'), 'status');
        $resolutions = DB::table('escrows')->whereBetween('created_at', [$from, $to])->whereNotNull('resolution')->groupBy('resolution')->pluck(DB::raw('COUNT(*)'), 'resolution');
        $avgDispute = DB::table('escrows')->whereBetween('created_at', [$from, $to])->whereNotNull('resolved_at')
            ->value(DB::raw('AVG(TIMESTAMPDIFF(MINUTE, created_at, resolved_at))'));
        $escrowTotal = (int) $escrows->sum();
        $disputed = (int) ($escrows['DISPUTED'] ?? 0) + (int) $resolutions->sum();

        return response()->json([
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'listings' => [
                'created' => $created, 'by_status' => $listings->map(fn ($v) => (int) $v)->all(),
                'sold_pct' => $created > 0 ? round($sold / $created * 100, 1) : null,
                'expired_pct' => $created > 0 ? round((int) ($listings['EXPIRED'] ?? 0) / $created * 100, 1) : null,
                'avg_hours_to_sell' => $avgSell !== null ? round((float) $avgSell / 60, 1) : null,
            ],
            'orders' => ['total' => (int) $orders->sum(), 'by_status' => $orders->map(fn ($v) => (int) $v)->all()],
            // Salud operativa (en vivo, no depende del rango): lo que marketplace:expire debería haber resuelto.
            'health' => [
                'overdue_escrows' => DB::table('escrows')
                    ->whereIn('status', ['CREATED', 'FUNDED', 'ASSET_LOCKED', 'READY_TO_SETTLE'])
                    ->where('expires_at', '<=', now()->subMinutes(15))->count(),
                'stale_orders' => DB::table('marketplace_orders')
                    ->where('status', 'PENDING')->where('created_at', '<=', now()->subMinutes(45))->count(),
                'expired_still_active' => DB::table('marketplace_listings')
                    ->where('status', 'ACTIVE')->whereNotNull('expires_at')->where('expires_at', '<=', now()->subMinutes(15))->count(),
            ],
            'trades' => $volume,
            'escrows' => [
                'total' => $escrowTotal, 'by_status' => $escrows->map(fn ($v) => (int) $v)->all(),
                'disputed' => $disputed,
                'dispute_pct' => $escrowTotal > 0 ? round($disputed / $escrowTotal * 100, 1) : null,
                'resolutions' => $resolutions->map(fn ($v) => (int) $v)->all(),
                'avg_hours_to_resolve' => $avgDispute !== null ? round((float) $avgDispute / 60, 1) : null,
            ],
        ]);
    }

    public function page() : Response
    {
        return Inertia::render('Growth/MarketplaceOutcomes', ['title' => 'Marketplace y anti-trampa']);
    }
}
