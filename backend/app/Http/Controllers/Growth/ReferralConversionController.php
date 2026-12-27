<?php

namespace App\Http\Controllers\Growth;

use App\Http\Controllers\Controller;
use App\Support\ShortCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Conversión de referidos: cuántos de los registrados con un código verifican su correo,
 * depositan y generan XP, por referente, con señales de abuso (misma IP, XP revocado).
 */
final class ReferralConversionController extends Controller
{
    /** GET /admin/referrals/overview?from=&to= (fecha de registro del referido) */
    public function overview(Request $request) : JsonResponse
    {
        $data = $request->validate(['from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date|after_or_equal:from']);
        $to = ! empty($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();
        $from = ! empty($data['from']) ? Carbon::parse($data['from'])->startOfDay() : $to->copy()->subDays(29)->startOfDay();

        $payload = ShortCache::remember(
            'referrals:overview:' . $from->toDateString() . ':' . $to->toDateString(),
            (int) config('referrals.overview_cache_seconds', 120),
            fn () => $this->compute($from, $to),
        );

        // La cola de revisión va fuera de la caché: tiene que verse al instante.
        $payload['pending_review'] = (int) DB::table('referral_xp_awards')->where('review_status', 'pending_review')->count();

        return response()->json($payload);
    }

    public function page() : Response
    {
        return Inertia::render('Growth/ReferralConversion', ['title' => 'Referidos']);
    }

    /** Agregación condicional sobre un único recorrido (premios 1:1 con el referido gracias al índice único). */
    private function compute(Carbon $from, Carbon $to) : array
    {
        $base = 'FROM users r
            JOIN users p ON p.id = r.referred_by_user_id
            LEFT JOIN referral_xp_awards x ON x.referred_user_id = r.id
            WHERE r.deleted_at IS NULL AND r.created_at BETWEEN ? AND ?';
        $granted = "x.review_status = 'granted' AND x.revoked_at IS NULL";
        $metrics = "COUNT(*) AS referred,
            SUM(CASE WHEN r.email_verified_at IS NOT NULL THEN 1 ELSE 0 END) AS verified,
            SUM(CASE WHEN r.first_deposit_at IS NOT NULL THEN 1 ELSE 0 END) AS depositors,
            SUM(CASE WHEN {$granted} THEN 1 ELSE 0 END) AS rewarded,
            SUM(CASE WHEN x.revoked_at IS NOT NULL THEN 1 ELSE 0 END) AS revoked,
            SUM(CASE WHEN x.review_status = 'pending_review' THEN 1 ELSE 0 END) AS under_review,
            SUM(CASE WHEN r.registration_ip IS NOT NULL AND r.registration_ip = p.registration_ip THEN 1 ELSE 0 END) AS same_ip,
            COALESCE(SUM(CASE WHEN {$granted} THEN x.xp_amount ELSE 0 END), 0) AS xp";

        $t = DB::selectOne("SELECT {$metrics},
            AVG(CASE WHEN r.email_verified_at IS NOT NULL THEN TIMESTAMPDIFF(MINUTE, r.created_at, r.email_verified_at) END) AS avg_verify_min,
            AVG(CASE WHEN r.first_deposit_at IS NOT NULL THEN TIMESTAMPDIFF(HOUR, r.created_at, r.first_deposit_at) END) AS avg_deposit_hours
            {$base}", [$from, $to]);
        $referrers = DB::select("SELECT p.username, {$metrics} {$base} GROUP BY p.id, p.username ORDER BY referred DESC LIMIT 20", [$from, $to]);
        $byDay = DB::select("SELECT DATE(r.created_at) AS day, COUNT(*) AS referred,
            SUM(CASE WHEN r.email_verified_at IS NOT NULL THEN 1 ELSE 0 END) AS verified
            {$base} GROUP BY DATE(r.created_at) ORDER BY day", [$from, $to]);

        $totalUsers = (int) DB::table('users')->whereNull('deleted_at')->where('is_system_account', false)
            ->whereBetween('created_at', [$from, $to])->count();

        $shape = fn ($r) => [
            'referred' => (int) $r->referred, 'verified' => (int) $r->verified, 'depositors' => (int) $r->depositors,
            'rewarded' => (int) $r->rewarded, 'revoked' => (int) $r->revoked, 'under_review' => (int) $r->under_review,
            'same_ip' => (int) $r->same_ip, 'xp' => (int) $r->xp,
            'verified_pct' => $r->referred > 0 ? round($r->verified / $r->referred * 100, 1) : 0.0,
            'deposit_pct' => $r->referred > 0 ? round($r->depositors / $r->referred * 100, 1) : 0.0,
        ];

        return [
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'totals' => $shape($t) + [
                'share_of_registrations_pct' => $totalUsers > 0 ? round($t->referred / $totalUsers * 100, 1) : 0.0,
                'avg_verify_minutes' => $t->avg_verify_min !== null ? round((float) $t->avg_verify_min, 1) : null,
                'avg_deposit_hours' => $t->avg_deposit_hours !== null ? round((float) $t->avg_deposit_hours, 1) : null,
            ],
            'by_day' => array_map(fn ($r) => ['day' => (string) $r->day, 'referred' => (int) $r->referred, 'verified' => (int) $r->verified], $byDay),
            'referrers' => array_map(fn ($r) => ['username' => $r->username] + $shape($r) + ['suspicious' => (int) $r->same_ip > 0 || (int) $r->revoked > 0], $referrers),
        ];
    }
}
