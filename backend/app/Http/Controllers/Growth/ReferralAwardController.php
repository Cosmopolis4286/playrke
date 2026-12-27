<?php

namespace App\Http\Controllers\Growth;

use App\Http\Controllers\Controller;
use App\Models\ReferralXpAward;
use App\Services\Referrals\ReferralAwardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Revisión de premios de referido: cola de «misma IP» (pending_review), historial y reversión.
 * Ver: users.view. Aprobar/rechazar/revertir: users.manage.
 */
final class ReferralAwardController extends Controller
{
    private const PAGE_SIZE = 20;

    public function __construct(private readonly ReferralAwardService $awards)
    {
    }

    public function approve(ReferralXpAward $award) : JsonResponse
    {
        $this->awards->approve($award, Auth::user());

        return response()->json(['success' => true, 'message' => 'Premio aprobado: XP entregado.']);
    }

    public function index(Request $request) : JsonResponse
    {
        $data = $request->validate([
            'status' => 'sometimes|nullable|in:pending_review,granted,rejected,revoked,all',
            'page' => 'sometimes|integer|min:1|max:1000',
        ]);
        $status = $data['status'] ?? 'pending_review';
        $page = (int) ($data['page'] ?? 1);

        $query = DB::table('referral_xp_awards as a')
            ->leftJoin('users as r', 'r.id', '=', 'a.referrer_id')
            ->leftJoin('users as d', 'd.id', '=', 'a.referred_user_id')
            ->when($status === 'revoked', fn ($q) => $q->whereNotNull('a.revoked_at'))
            ->when(in_array($status, ['pending_review', 'rejected'], true), fn ($q) => $q->where('a.review_status', $status))
            ->when($status === 'granted', fn ($q) => $q->where('a.review_status', 'granted')->whereNull('a.revoked_at'));

        $rows = (clone $query)->orderByDesc('a.created_at')->orderByDesc('a.id')->offset(($page - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE + 1)
            ->get(['a.id', 'a.xp_amount', 'a.review_status', 'a.referred_registration_ip', 'a.created_at', 'a.revoked_at', 'a.revoked_reason', 'r.username as referrer', 'd.username as referred']);

        return response()->json([
            'data' => $rows->take(self::PAGE_SIZE)->map(fn ($r) => [
                'id' => (string) $r->id,
                'referrer' => $r->referrer,
                'referred' => $r->referred,
                'xp' => (int) $r->xp_amount,
                'status' => $r->revoked_at ? 'revoked' : $r->review_status,
                'ip' => $r->referred_registration_ip,
                'reason' => $r->revoked_reason,
                'created_at' => (string) $r->created_at,
            ])->values(),
            'has_more' => $rows->count() > self::PAGE_SIZE,
            'pending_review' => (int) DB::table('referral_xp_awards')->where('review_status', 'pending_review')->count(),
        ]);
    }

    public function reject(ReferralXpAward $award, Request $request) : JsonResponse
    {
        $data = $request->validate(['reason' => 'sometimes|nullable|string|max:500']);
        $this->awards->reject($award, Auth::user(), $data['reason'] ?? null);

        return response()->json(['success' => true, 'message' => 'Premio rechazado.']);
    }

    public function revoke(ReferralXpAward $award, Request $request) : JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:500']);
        $this->awards->revoke($award, Auth::user(), $data['reason']);

        return response()->json(['success' => true, 'message' => 'Premio revertido: XP restado.']);
    }
}
