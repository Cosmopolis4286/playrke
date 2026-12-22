<?php

namespace App\Http\Controllers\Growth;

use App\Http\Controllers\Controller;
use App\Models\AcquisitionCost;
use App\Services\Acquisition\SignupAttributionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Adquisición: de dónde llegan los registros y cuántos terminan depositando, por canal,
 * campaña, dispositivo y país, contra el gasto cargado. Cohorte = usuarios registrados en el rango.
 */
final class AcquisitionController extends Controller
{
    /** Depósito acreditado por usuario (USDT a billetera + compras de productos), a la fecha. */
    private const DEPOSITS_SUBQUERY = "
        SELECT user_id, SUM(amt) AS amt FROM (
            SELECT user_id, credited_amount AS amt FROM usdt_deposit_orders WHERE status = 'CREDITED'
            UNION ALL
            SELECT user_id, received_amount AS amt FROM payment_orders WHERE status = 'CREDITED'
        ) x GROUP BY user_id";

    public function page() : Response
    {
        return Inertia::render('Growth/Acquisition', ['title' => 'Adquisición']);
    }

    /** GET /admin/acquisition?from=&to= */
    public function overview(Request $request) : JsonResponse
    {
        [$from, $to] = $this->range($request);

        $spendBySource = AcquisitionCost::whereBetween('spent_on', [$from->toDateString(), $to->toDateString()])
            ->groupBy('source')->pluck(DB::raw('SUM(amount_usd)'), 'source')->map(fn ($v) => (float) $v);
        $spendByCampaign = AcquisitionCost::whereBetween('spent_on', [$from->toDateString(), $to->toDateString()])
            ->whereNotNull('campaign')->groupBy('source', 'campaign')
            ->get(['source', 'campaign', DB::raw('SUM(amount_usd) as total')])
            ->mapWithKeys(fn ($r) => [$r->source . '|' . $r->campaign => (float) $r->total]);

        $by = fn (string $expr, string $join = '', int $limit = 20) => $this->grouped($expr, $join, $from, $to, $limit);

        $sources = collect($by("COALESCE(u.signup_source, 'sin-dato')"))->map(function($r) use ($spendBySource) {
            $spend = (float) ($spendBySource[$r['key']] ?? 0);

            return $r + [
                'spend' => round($spend, 2),
                'cost_per_registration' => $r['registrations'] > 0 && $spend > 0 ? round($spend / $r['registrations'], 2) : null,
                'cost_per_depositor' => $r['depositors'] > 0 && $spend > 0 ? round($spend / $r['depositors'], 2) : null,
            ];
        })->all();

        $campaigns = collect($by("CONCAT(COALESCE(u.signup_source, 'sin-dato'), '|', u.signup_campaign)", 'AND u.signup_campaign IS NOT NULL', 15))->map(function($r) use ($spendByCampaign) {
            [$source, $campaign] = explode('|', $r['key'], 2);
            $spend = (float) ($spendByCampaign[$r['key']] ?? 0);

            return ['source' => $source, 'campaign' => $campaign, 'spend' => round($spend, 2)] + $r;
        })->all();

        $total = DB::table('users')->whereNull('deleted_at')->where('is_system_account', false)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('COUNT(*) as regs, COALESCE(SUM(first_deposit_at IS NOT NULL), 0) as dep, COALESCE(SUM(signup_source IS NULL), 0) as untracked')->first();

        return response()->json([
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'totals' => [
                'registrations' => (int) $total->regs,
                'depositors' => (int) $total->dep,
                'conversion_pct' => $total->regs > 0 ? round($total->dep / $total->regs * 100, 1) : 0.0,
                'untracked' => (int) $total->untracked,
                'spend' => round((float) $spendBySource->sum(), 2),
            ],
            'by_source' => $sources,
            'by_campaign' => $campaigns,
            'by_device' => $by("COALESCE(u.signup_device, 'sin-dato')"),
            'by_country' => $by("COALESCE(c.name, 'sin-dato')", 'LEFT JOIN countries c ON c.id = u.country_id', 10),
        ]);
    }

    /** GET /admin/acquisition/costs?from=&to= */
    public function costs(Request $request) : JsonResponse
    {
        [$from, $to] = $this->range($request);

        return response()->json(['data' => AcquisitionCost::whereBetween('spent_on', [$from->toDateString(), $to->toDateString()])
            ->orderByDesc('spent_on')->orderByDesc('id')->limit(200)->get()
            ->map(fn ($c) => [
                'id' => (string) $c->id, 'source' => $c->source, 'campaign' => $c->campaign,
                'spent_on' => $c->spent_on->toDateString(), 'amount_usd' => $c->amount_usd, 'note' => $c->note,
            ])->all()]);
    }

    /** POST /admin/acquisition/costs */
    public function storeCost(Request $request) : JsonResponse
    {
        $data = $request->validate([
            'source' => 'required|string|max:60',
            'campaign' => 'nullable|string|max:100',
            'spent_on' => 'required|date',
            'amount_usd' => 'required|numeric|min:0.01|max:10000000',
            'note' => 'nullable|string|max:200',
        ]);

        $cost = AcquisitionCost::create([
            'source' => SignupAttributionService::clean($data['source']) ?? 'sin-dato',
            'campaign' => SignupAttributionService::clean($data['campaign'] ?? null, 100),
            'spent_on' => $data['spent_on'],
            'amount_usd' => round((float) $data['amount_usd'], 2),
            'note' => $data['note'] ?? null,
            'created_by' => (string) $request->user()->id,
        ]);

        return response()->json(['id' => (string) $cost->id], 201);
    }

    /** DELETE /admin/acquisition/costs/{cost} */
    public function destroyCost(string $cost) : JsonResponse
    {
        AcquisitionCost::whereKey($cost)->firstOrFail()->delete();

        return response()->json(['deleted' => true]);
    }

    /** @return list<array<string,mixed>> */
    private function grouped(string $keyExpr, string $join, Carbon $from, Carbon $to, int $limit) : array
    {
        // $keyExpr y $join son constantes de este controlador (nunca entrada del usuario).
        $extra = str_starts_with($join, 'AND') ? $join : '';
        $joinSql = $extra === '' ? $join : '';
        $rows = DB::select("
            SELECT {$keyExpr} AS k,
                COUNT(*) AS regs,
                COALESCE(SUM(u.email_verified_at IS NOT NULL), 0) AS verified,
                COALESCE(SUM(u.first_deposit_at IS NOT NULL), 0) AS depositors,
                COALESCE(SUM(d.amt), 0) AS deposits
            FROM users u
            {$joinSql}
            LEFT JOIN (" . self::DEPOSITS_SUBQUERY . ") d ON d.user_id = u.id
            WHERE u.deleted_at IS NULL AND u.is_system_account = 0 AND u.created_at BETWEEN ? AND ? {$extra}
            GROUP BY k ORDER BY regs DESC LIMIT {$limit}
        ", [$from, $to]);

        return array_map(fn ($r) => [
            'key' => (string) $r->k,
            'registrations' => (int) $r->regs,
            'verified' => (int) $r->verified,
            'depositors' => (int) $r->depositors,
            'conversion_pct' => $r->regs > 0 ? round($r->depositors / $r->regs * 100, 1) : 0.0,
            'deposits_usd' => round((float) $r->deposits, 2),
        ], $rows);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function range(Request $request) : array
    {
        $data = $request->validate(['from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date|after_or_equal:from']);
        $to = ! empty($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();
        $from = ! empty($data['from']) ? Carbon::parse($data['from'])->startOfDay() : $to->copy()->subDays(29)->startOfDay();

        return [$from, $to];
    }
}
