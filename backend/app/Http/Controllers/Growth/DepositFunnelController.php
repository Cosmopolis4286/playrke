<?php

namespace App\Http\Controllers\Growth;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Embudo de depósitos: cuántas órdenes se crean, se detectan en la red, se acreditan o se
 * pierden (expiran/fallan), y cuánto tardan los usuarios en hacer su primer depósito.
 */
final class DepositFunnelController extends Controller
{
    public function page() : Response
    {
        return Inertia::render('Growth/DepositFunnel', ['title' => 'Embudo de depósitos']);
    }

    /** GET /admin/deposits/funnel?from=&to= */
    public function funnel(Request $request) : JsonResponse
    {
        $data = $request->validate(['from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date|after_or_equal:from']);
        $to = ! empty($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();
        $from = ! empty($data['from']) ? Carbon::parse($data['from'])->startOfDay() : $to->copy()->subDays(29)->startOfDay();

        $wallet = DB::table('usdt_deposit_orders')->whereBetween('created_at', [$from, $to])->first([
            DB::raw('COUNT(*) as created'),
            DB::raw('COALESCE(SUM(detected_at IS NOT NULL), 0) as detected'),
            DB::raw("COALESCE(SUM(status = 'CREDITED'), 0) as credited"),
            DB::raw("COALESCE(SUM(status = 'EXPIRED'), 0) as expired"),
            DB::raw("COALESCE(SUM(status = 'REJECTED'), 0) as rejected"),
            DB::raw("COALESCE(SUM(status = 'MANUAL_REVIEW'), 0) as manual_review"),
            DB::raw("COALESCE(SUM(CASE WHEN status = 'CREDITED' THEN credited_amount END), 0) as amount"),
            DB::raw("COALESCE(AVG(CASE WHEN status = 'CREDITED' AND credited_at IS NOT NULL THEN TIMESTAMPDIFF(MINUTE, created_at, credited_at) END), 0) as avg_minutes"),
        ]);

        $orders = DB::table('payment_orders')->whereBetween('created_at', [$from, $to])->first([
            DB::raw('COUNT(*) as created'),
            DB::raw('COALESCE(SUM(detected_at IS NOT NULL), 0) as detected'),
            DB::raw('COALESCE(SUM(confirmed_at IS NOT NULL), 0) as confirmed'),
            DB::raw("COALESCE(SUM(status = 'CREDITED'), 0) as credited"),
            DB::raw("COALESCE(SUM(status = 'EXPIRED'), 0) as expired"),
            DB::raw("COALESCE(SUM(status IN ('FAILED','CANCELLED')), 0) as failed"),
            DB::raw("COALESCE(SUM(status IN ('UNDERPAID','OVERPAID')), 0) as mismatched"),
            DB::raw("COALESCE(SUM(CASE WHEN status = 'CREDITED' THEN received_amount END), 0) as amount"),
        ]);

        $cohort = DB::table('users')->whereNull('deleted_at')->where('is_system_account', false)
            ->whereBetween('created_at', [$from, $to])->first([
                DB::raw('COUNT(*) as registered'),
                DB::raw('COALESCE(SUM(email_verified_at IS NOT NULL), 0) as verified'),
                DB::raw('COALESCE(SUM(first_deposit_at IS NOT NULL), 0) as deposited'),
                DB::raw('COALESCE(SUM(first_deposit_at IS NOT NULL AND TIMESTAMPDIFF(HOUR, created_at, first_deposit_at) < 24), 0) as within_day'),
                DB::raw('COALESCE(SUM(first_deposit_at IS NOT NULL AND TIMESTAMPDIFF(DAY, created_at, first_deposit_at) < 7), 0) as within_week'),
                DB::raw('COALESCE(AVG(CASE WHEN first_deposit_at IS NOT NULL THEN TIMESTAMPDIFF(HOUR, created_at, first_deposit_at) END), 0) as avg_hours'),
            ]);

        $byDay = DB::table('usdt_deposit_orders')->whereBetween('created_at', [$from, $to])
            ->groupBy(DB::raw('DATE(created_at)'))->orderBy(DB::raw('DATE(created_at)'))
            ->get([DB::raw('DATE(created_at) as day'), DB::raw('COUNT(*) as created'), DB::raw("SUM(status = 'CREDITED') as credited")])
            ->map(fn ($r) => ['day' => $r->day, 'created' => (int) $r->created, 'credited' => (int) $r->credited])->all();

        $pct = fn ($a, $b) => $b > 0 ? round($a / $b * 100, 1) : 0.0;

        return response()->json([
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'wallet_deposits' => [
                'created' => (int) $wallet->created, 'detected' => (int) $wallet->detected, 'credited' => (int) $wallet->credited,
                'expired' => (int) $wallet->expired, 'rejected' => (int) $wallet->rejected, 'manual_review' => (int) $wallet->manual_review,
                'amount_usd' => round((float) $wallet->amount, 2),
                'avg_minutes_to_credit' => round((float) $wallet->avg_minutes, 1),
                'conversion_pct' => $pct($wallet->credited, $wallet->created),
                'by_day' => $byDay,
            ],
            'product_orders' => [
                'created' => (int) $orders->created, 'detected' => (int) $orders->detected, 'confirmed' => (int) $orders->confirmed,
                'credited' => (int) $orders->credited, 'expired' => (int) $orders->expired, 'failed' => (int) $orders->failed,
                'mismatched' => (int) $orders->mismatched, 'amount_usd' => round((float) $orders->amount, 2),
                'conversion_pct' => $pct($orders->credited, $orders->created),
            ],
            'first_deposit' => [
                'registered' => (int) $cohort->registered, 'verified' => (int) $cohort->verified, 'deposited' => (int) $cohort->deposited,
                'within_day' => (int) $cohort->within_day, 'within_week' => (int) $cohort->within_week,
                'avg_hours' => round((float) $cohort->avg_hours, 1),
                'conversion_pct' => $pct($cohort->deposited, $cohort->registered),
            ],
        ]);
    }
}
