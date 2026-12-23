<?php

namespace App\Http\Controllers\Growth;

use App\Http\Controllers\Controller;
use App\Domains\Wallet\Models\WalletMovement;
use App\Models\KycDocument;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * SLA de revisiones manuales: cuánto tardan en resolverse los documentos KYC y los
 * depósitos/retiros que requieren aprobación, y por qué se rechazan.
 */
final class ReviewSlaController extends Controller
{
    /** Objetivo de resolución en horas (config('review.sla_hours')). */
    private function slaHours() : int
    {
        return max(1, (int) config('review.sla_hours', 24));
    }

    public function page() : Response
    {
        return Inertia::render('Growth/ReviewSla', ['title' => 'SLA de revisiones']);
    }

    /** GET /admin/review-sla?from=&to= */
    public function overview(Request $request) : JsonResponse
    {
        $data = $request->validate(['from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date|after_or_equal:from']);
        $to = ! empty($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();
        $from = ! empty($data['from']) ? Carbon::parse($data['from'])->startOfDay() : $to->copy()->subDays(29)->startOfDay();

        $kycQuery = fn () => DB::table('kyc_documents')->whereBetween('created_at', [$from, $to]);
        $kycMinutes = $kycQuery()->whereNotNull('reviewed_at')
            ->selectRaw('TIMESTAMPDIFF(MINUTE, created_at, reviewed_at) as m')->orderBy('m')->limit(20000)->pluck('m')->map(fn ($m) => max(0, (int) $m))->all();

        $codes = $kycQuery()->where('status', KycDocument::STATUS_REJECTED)->groupBy('rejection_code')
            ->pluck(DB::raw('COUNT(*)'), 'rejection_code');
        $rejectionCodes = collect(KycDocument::REJECTION_CODES)->map(fn ($label, $code) => [
            'code' => $code, 'label' => $label, 'count' => (int) ($codes[$code] ?? 0),
        ])->values()->all();
        $noCode = (int) ($codes[''] ?? 0) + (int) ($codes[null] ?? 0);
        if ($noCode > 0) {
            $rejectionCodes[] = ['code' => 'unknown', 'label' => 'Sin código (anterior)', 'count' => $noCode];
        }

        $kyc = $this->summarize($kycMinutes) + [
            'submitted' => (int) $kycQuery()->count(),
            'approved' => (int) $kycQuery()->where('status', KycDocument::STATUS_APPROVED)->count(),
            'rejected' => (int) $kycQuery()->where('status', KycDocument::STATUS_REJECTED)->count(),
            'pending_now' => (int) DB::table('kyc_documents')->where('status', KycDocument::STATUS_PENDING)->count(),
            'oldest_pending_hours' => $this->oldestPendingHours('kyc_documents', 'status', KycDocument::STATUS_PENDING),
            'rejection_codes' => $rejectionCodes,
        ];

        $movements = [];
        foreach (['DEPOSIT' => 'Depósitos', 'WITHDRAWAL' => 'Retiros'] as $type => $label) {
            $q = fn () => DB::table('wallet_movements')->where('type', $type)->whereBetween('created_at', [$from, $to]);
            $minutes = $q()->whereIn('status', ['COMPLETED', 'REJECTED'])->whereNotNull('processed_at')->whereNotNull('processed_by')
                ->selectRaw('TIMESTAMPDIFF(MINUTE, created_at, processed_at) as m')->orderBy('m')->limit(20000)->pluck('m')->map(fn ($m) => max(0, (int) $m))->all();
            $byCode = $q()->where('status', 'REJECTED')->whereNotNull('processed_by')->groupBy('rejection_code')
                ->pluck(DB::raw('COUNT(*)'), 'rejection_code');
            $codes = collect(WalletMovement::REJECTION_CODES)->map(fn ($l, $code) => [
                'code' => $code, 'label' => $l, 'count' => (int) ($byCode[$code] ?? 0),
            ])->values()->all();
            $unknown = (int) ($byCode[''] ?? 0) + (int) ($byCode[null] ?? 0);
            if ($unknown > 0) {
                $codes[] = ['code' => 'unknown', 'label' => 'Sin código (anterior)', 'count' => $unknown];
            }

            $movements[] = $this->summarize($minutes) + [
                'rejection_codes' => $codes,
                'type' => $type, 'label' => $label,
                'resolved' => count($minutes),
                'rejected' => (int) $q()->where('status', 'REJECTED')->whereNotNull('processed_by')->count(),
                'pending_now' => (int) DB::table('wallet_movements')->where('type', $type)->where('status', 'PENDING')->count(),
                'oldest_pending_hours' => $this->oldestPendingHours('wallet_movements', 'status', 'PENDING', 'type', $type),
            ];
        }

        return response()->json([
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'sla_hours' => $this->slaHours(),
            'kyc' => $kyc,
            'movements' => $movements,
        ]);
    }

    /** @param list<int> $minutes ordenados ascendente */
    private function summarize(array $minutes) : array
    {
        $n = count($minutes);
        $pick = fn (float $p) => $n === 0 ? null : round($minutes[(int) min($n - 1, max(0, ceil($p * $n) - 1))] / 60, 1);
        $limit = $this->slaHours() * 60;

        return [
            'avg_hours' => $n ? round(array_sum($minutes) / $n / 60, 1) : null,
            'median_hours' => $pick(0.5),
            'p90_hours' => $pick(0.9),
            'within_sla_pct' => $n ? round(count(array_filter($minutes, fn ($m) => $m <= $limit)) / $n * 100, 1) : null,
        ];
    }

    private function oldestPendingHours(string $table, string $col, string $val, ?string $col2 = null, ?string $val2 = null) : ?float
    {
        $q = DB::table($table)->where($col, $val);
        if ($col2) {
            $q->where($col2, $val2);
        }
        $oldest = $q->min('created_at');

        return $oldest ? round(Carbon::parse($oldest)->diffInMinutes(now()) / 60, 1) : null;
    }
}
