<?php

namespace App\Http\Controllers\Security;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserConsentEvent;
use App\Models\UserSecurityEvent;
use App\Services\TosService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Seguridad de cuentas: historial de accesos/credenciales y consentimientos.
 * - Jugador/usuario: su propia actividad (`mine`).
 * - Administración (users.view): resumen global, historial de un usuario y página.
 */
final class SecurityEventsController extends Controller
{
    private const FAILURE_ALERT_THRESHOLD = 5;
    private const MINE_LIMIT = 30;
    private const USER_LIMIT = 100;

    public function __construct(private readonly TosService $tosService)
    {
    }

    /** GET /admin/security — página de seguridad de cuentas. */
    public function page() : Response
    {
        return Inertia::render('Security/AccountSecurity', ['title' => 'Seguridad de cuentas']);
    }

    /** GET /admin/security/overview?from=&to= — accesos, credenciales y consentimientos. */
    public function overview(Request $request) : JsonResponse
    {
        [$from, $to] = $this->range($request);
        $events = fn () => DB::table('user_security_events as e')->whereBetween('e.created_at', [$from, $to]);

        $logins = $events()->whereIn('e.event', [UserSecurityEvent::LOGIN_SUCCESS, UserSecurityEvent::LOGIN_FAILED])->first([
            DB::raw("COALESCE(SUM(e.event = 'login_success'), 0) as ok"),
            DB::raw("COALESCE(SUM(e.event = 'login_failed'), 0) as failed"),
            DB::raw("COUNT(DISTINCT CASE WHEN e.event = 'login_success' THEN e.user_id END) as users"),
            DB::raw("COUNT(DISTINCT CASE WHEN e.event = 'login_success' THEN e.ip_address END) as ips"),
            DB::raw("COALESCE(SUM(e.event = 'login_success' AND e.is_new_ip = 1), 0) as new_ip"),
        ]);

        $byDay = $events()->whereIn('e.event', [UserSecurityEvent::LOGIN_SUCCESS, UserSecurityEvent::LOGIN_FAILED])
            ->groupBy(DB::raw('DATE(e.created_at)'))->orderBy(DB::raw('DATE(e.created_at)'))
            ->get([DB::raw('DATE(e.created_at) as day'),
                DB::raw("SUM(e.event = 'login_success') as ok"), DB::raw("SUM(e.event = 'login_failed') as failed")])
            ->map(fn ($r) => ['day' => $r->day, 'ok' => (int) $r->ok, 'failed' => (int) $r->failed])->all();

        $failedByIp = $events()->where('e.event', UserSecurityEvent::LOGIN_FAILED)->whereNotNull('e.ip_address')
            ->groupBy('e.ip_address')->orderByDesc(DB::raw('COUNT(*)'))->limit(10)
            ->get(['e.ip_address', DB::raw('COUNT(*) as failures'),
                DB::raw('COUNT(DISTINCT COALESCE(e.user_id, e.identifier)) as accounts'), DB::raw('MAX(e.created_at) as last_at')])
            ->map(fn ($r) => [
                'ip' => $r->ip_address, 'failures' => (int) $r->failures, 'accounts' => (int) $r->accounts,
                'last_at' => $r->last_at, 'suspicious' => (int) $r->failures >= self::FAILURE_ALERT_THRESHOLD,
            ])->all();

        $failedByAccount = $events()->where('e.event', UserSecurityEvent::LOGIN_FAILED)->whereNotNull('e.user_id')
            ->join('users as u', 'u.id', '=', 'e.user_id')
            ->groupBy('e.user_id', 'u.username')->orderByDesc(DB::raw('COUNT(*)'))->limit(10)
            ->get(['u.username', DB::raw('COUNT(*) as failures'), DB::raw('COUNT(DISTINCT e.ip_address) as ips')])
            ->map(fn ($r) => ['username' => $r->username, 'failures' => (int) $r->failures, 'ips' => (int) $r->ips,
                'suspicious' => (int) $r->failures >= self::FAILURE_ALERT_THRESHOLD])->all();

        $credentials = $events()->whereNotIn('e.event', [UserSecurityEvent::LOGIN_SUCCESS, UserSecurityEvent::LOGIN_FAILED, UserSecurityEvent::LOGOUT])
            ->groupBy('e.event')->pluck(DB::raw('COUNT(*)'), 'e.event');

        $current = $this->tosService->currentVersionString();
        $eligible = DB::table('users')->whereNull('deleted_at')->where('is_system_account', false);
        $total = (int) (clone $eligible)->count();
        $onCurrent = $current !== null ? (int) (clone $eligible)->where('tos_accepted_version', $current)->count() : 0;

        return response()->json([
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'logins' => [
                'ok' => (int) ($logins->ok ?? 0), 'failed' => (int) ($logins->failed ?? 0),
                'users' => (int) ($logins->users ?? 0), 'ips' => (int) ($logins->ips ?? 0),
                'new_ip' => (int) ($logins->new_ip ?? 0), 'by_day' => $byDay,
            ],
            'failed_by_ip' => $failedByIp,
            'failed_by_account' => $failedByAccount,
            'credentials' => collect(UserSecurityEvent::LABELS)
                ->except([UserSecurityEvent::LOGIN_SUCCESS, UserSecurityEvent::LOGIN_FAILED, UserSecurityEvent::LOGOUT])
                ->map(fn ($label, $event) => ['event' => $event, 'label' => $label, 'count' => (int) ($credentials[$event] ?? 0)])
                ->values()->all(),
            'consent' => [
                'current_version' => $current,
                'users' => $total,
                'on_current' => $onCurrent,
                'pct_on_current' => $total > 0 ? round($onCurrent / $total * 100, 1) : 0.0,
                'accepted_in_range' => (int) DB::table('user_consent_events')->where('type', UserConsentEvent::TYPE_TOS)
                    ->whereBetween('created_at', [$from, $to])->count(),
                'by_version' => DB::table('users')->whereNull('deleted_at')->where('is_system_account', false)
                    ->whereNotNull('tos_accepted_version')->groupBy('tos_accepted_version')
                    ->orderByDesc(DB::raw('COUNT(*)'))->limit(10)
                    ->get(['tos_accepted_version as version', DB::raw('COUNT(*) as users')])
                    ->map(fn ($r) => ['version' => $r->version, 'users' => (int) $r->users])->all(),
            ],
        ]);
    }

    /** GET /admin/security/users/{user}/events — accesos, credenciales y consentimientos de un usuario. */
    public function userEvents(User $user) : JsonResponse
    {
        return response()->json([
            'user' => ['id' => (string) $user->id, 'username' => $user->username, 'status' => $user->status],
            'events' => $this->eventsOf((string) $user->id, self::USER_LIMIT, true),
            'consents' => $this->consentsOf((string) $user->id),
        ]);
    }

    /** GET /admin/security/lookup?username= — lo mismo que userEvents, buscando por nombre de usuario exacto. */
    public function lookup(Request $request) : JsonResponse
    {
        $data = $request->validate(['username' => 'required|string|max:80']);
        $user = User::where('username', trim($data['username']))->first();

        return $user ? $this->userEvents($user) : response()->json(['message' => 'Usuario no encontrado.'], 404);
    }

    /** GET /profile/security-activity — la propia actividad de la cuenta. */
    public function mine() : JsonResponse
    {
        $userId = (string) Auth::id();

        return response()->json([
            'events' => $this->eventsOf($userId, self::MINE_LIMIT, false),
            'consents' => $this->consentsOf($userId),
        ]);
    }

    private function consentsOf(string $userId) : array
    {
        return UserConsentEvent::where('user_id', $userId)->orderByDesc('created_at')->limit(50)
            ->get(['type', 'action', 'document_version', 'source', 'ip_address', 'created_at'])
            ->map(fn ($c) => [
                'type' => $c->type, 'action' => $c->action, 'version' => $c->document_version,
                'source' => $c->source, 'ip' => $c->ip_address, 'at' => $c->created_at?->toIso8601String(),
            ])->all();
    }

    private function eventsOf(string $userId, int $limit, bool $withAgent) : array
    {
        return UserSecurityEvent::where('user_id', $userId)->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get()
            ->map(fn ($e) => [
                'event' => $e->event,
                'label' => UserSecurityEvent::LABELS[$e->event] ?? $e->event,
                'ip' => $e->ip_address,
                'device' => $e->device,
                'is_new_ip' => (bool) $e->is_new_ip,
                'at' => $e->created_at?->toIso8601String(),
            ] + ($withAgent ? ['user_agent' => $e->user_agent, 'metadata' => $e->metadata] : []))->all();
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function range(Request $request) : array
    {
        $data = $request->validate([
            'from' => 'sometimes|nullable|date',
            'to' => 'sometimes|nullable|date|after_or_equal:from',
        ]);

        $to = ! empty($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();
        $from = ! empty($data['from']) ? Carbon::parse($data['from'])->startOfDay() : $to->copy()->subDays(29)->startOfDay();

        return [$from, $to];
    }
}
