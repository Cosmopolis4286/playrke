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
 * Conversión de referidos: cuántos de los registrados con un código verifican su correo,
 * depositan y generan XP, por referente, con señales de abuso (misma IP, XP revocado).
 */
final class ReferralConversionController extends Controller
{
    public function page() : Response
    {
        return Inertia::render('Growth/ReferralConversion', ['title' => 'Referidos']);
    }

    /** GET /admin/referrals/overview?from=&to= (fecha de registro del referido) */
    public function overview(Request $request) : JsonResponse
    {
        $data = $request->validate(['from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date|after_or_equal:from']);
        $to = ! empty($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();
        $from = ! empty($data['from']) ? Carbon::parse($data['from'])->startOfDay() : $to->copy()->subDays(29)->startOfDay();

        $base = "FROM users r
            JOIN users p ON p.id = r.referred_by_user_id
            LEFT JOIN referral_xp_awards x ON x.referred_user_id = r.id
            WHERE r.deleted_at IS NULL AND r.created_at BETWEEN ? AND ?";
        $metrics = "COUNT(DISTINCT r.id) AS referred,
            COUNT(DISTINCT CASE WHEN r.email_verified_at IS NOT NULL THEN r.id END) AS verified,
            COUNT(DISTINCT CASE WHEN r.first_deposit_at IS NOT NULL THEN r.id END) AS depositors,
            COUNT(DISTINCT CASE WHEN x.id IS NOT NULL AND x.revoked_at IS NULL THEN r.id END) AS rewarded,
            COUNT(DISTINCT CASE WHEN x.revoked_at IS NOT NULL THEN r.id END) AS revoked,
            COUNT(DISTINCT CASE WHEN r.registration_ip IS NOT NULL AND r.registration_ip = p.registration_ip THEN r.id END) AS same_ip,
            COALESCE(SUM(CASE WHEN x.revoked_at IS NULL THEN x.xp_amount END), 0) AS xp";

        $t = DB::selectOne("SELECT {$metrics} {$base}", [$from, $to]);
        $referrers = DB::select("SELECT p.username, {$metrics} {$base} GROUP BY p.id, p.username ORDER BY referred DESC LIMIT 20", [$from, $to]);

        $totalUsers = (int) DB::table('users')->whereNull('deleted_at')->where('is_system_account', false)
            ->whereBetween('created_at', [$from, $to])->count();

        $shape = fn ($r) => [
            'referred' => (int) $r->referred, 'verified' => (int) $r->verified, 'depositors' => (int) $r->depositors,
            'rewarded' => (int) $r->rewarded, 'revoked' => (int) $r->revoked, 'same_ip' => (int) $r->same_ip,
            'xp' => (int) $r->xp,
            'verified_pct' => $r->referred > 0 ? round($r->verified / $r->referred * 100, 1) : 0.0,
            'deposit_pct' => $r->referred > 0 ? round($r->depositors / $r->referred * 100, 1) : 0.0,
        ];

        return response()->json([
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'totals' => $shape($t) + ['share_of_registrations_pct' => $totalUsers > 0 ? round($t->referred / $totalUsers * 100, 1) : 0.0],
            'referrers' => array_map(fn ($r) => ['username' => $r->username] + $shape($r) + ['suspicious' => (int) $r->same_ip > 0 || (int) $r->revoked > 0], $referrers),
        ]);
    }
}
