<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ReferralController extends Controller
{
    /**
     * Visitar /referrals/r/{code} deja una cookie temporal (15 días) que
     * RegisteredUserController::store() lee al crear la cuenta para
     * vincular referred_by_user_id — igual que antes, pero sin requerir
     * sesión iniciada (esta ruta debe ser accesible por un visitante nuevo,
     * no solo por un usuario ya autenticado).
     *
     * Un código inexistente no deja cookie — RegisteredUserController::store()
     * ya tolera un código inválido (no bloquea el registro), pero sin este
     * guard cualquier string en la URL quedaba 15 días en la cookie del
     * visitante sin propósito.
     */
    /**
     * Guarda el código en una cookie (15 días, primer toque) SIN consultar la base: así el enlace no sirve para saber qué
     * códigos existen. El registro es quien valida el código (y lo ignora si no existe o el referente no está activo).
     */
    public function link(Request $request, string $referralCode) : RedirectResponse
    {
        if (! $request->hasCookie('referral') && preg_match('/^[A-Za-z0-9]{4,20}$/', $referralCode) === 1) {
            return redirect('/register')->withCookie(cookie('referral', strtoupper($referralCode), 60 * 24 * 15));
        }

        return redirect('/register');
    }

    /**
     * Resumen del referente: totales y lista paginada con el estado de cada referido. Solo `username` (nunca el nombre real).
     * Estados: registered (sin verificar), verified (sin premio aún), rewarded, under_review (misma IP) y rejected/revoked.
     */
    public function summary(Request $request) : JsonResponse
    {
        $data = $request->validate(['page' => 'sometimes|integer|min:1|max:1000', 'per_page' => 'sometimes|integer|min:1|max:50']);
        $page = (int) ($data['page'] ?? 1);
        $perPage = (int) ($data['per_page'] ?? 20);
        $user = Auth::user();

        $base = DB::table('users as u')->leftJoin('referral_xp_awards as a', 'a.referred_user_id', '=', 'u.id')
            ->where('u.referred_by_user_id', $user->id)->whereNull('u.deleted_at');

        $rows = (clone $base)->orderByDesc('u.created_at')->orderByDesc('u.id')->offset(($page - 1) * $perPage)->limit($perPage + 1)
            ->get(['u.id', 'u.username', 'u.created_at', 'u.email_verified_at', 'a.review_status', 'a.revoked_at', 'a.xp_amount']);

        $totals = (clone $base)->selectRaw(
            'COUNT(*) AS total, '
            . 'SUM(CASE WHEN u.email_verified_at IS NOT NULL THEN 1 ELSE 0 END) AS verified, '
            . "SUM(CASE WHEN a.review_status = 'granted' AND a.revoked_at IS NULL THEN 1 ELSE 0 END) AS rewarded, "
            . "SUM(CASE WHEN a.review_status = 'pending_review' THEN 1 ELSE 0 END) AS under_review, "
            . "COALESCE(SUM(CASE WHEN a.review_status = 'granted' AND a.revoked_at IS NULL THEN a.xp_amount ELSE 0 END), 0) AS xp",
        )->first();

        $state = function($r) : string {
            if ($r->revoked_at) {
                return 'revoked';
            }

            return match (true) {
                $r->review_status === 'granted' => 'rewarded',
                $r->review_status === 'pending_review' => 'under_review',
                $r->review_status === 'rejected' => 'rejected',
                $r->email_verified_at !== null => 'verified',
                default => 'registered',
            };
        };

        return response()->json([
            'success' => true,
            'referral_code' => $user->referral_code,
            'referral_link' => route('referral.link', ['referralCode' => $user->referral_code]),
            'total_referrals' => (int) $totals->total,
            'summary' => [
                'total' => (int) $totals->total,
                'verified' => (int) $totals->verified,
                'rewarded' => (int) $totals->rewarded,
                'under_review' => (int) $totals->under_review,
                'xp' => (int) $totals->xp,
            ],
            'referrals' => $rows->take($perPage)->map(fn ($r) => [
                'id' => (string) $r->id,
                'username' => $r->username,
                'joined_at' => $r->created_at ? Carbon::parse($r->created_at)->toISOString() : null,
                'status' => $state($r),
                'xp' => $r->review_status === 'granted' && ! $r->revoked_at ? (int) $r->xp_amount : 0,
            ])->values(),
            'has_more' => $rows->count() > $perPage,
            'page' => $page,
        ]);
    }
}
