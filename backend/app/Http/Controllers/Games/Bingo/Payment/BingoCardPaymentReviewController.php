<?php

namespace App\Http\Controllers\Games\Bingo\Payment;

use App\Domains\Games\Bingo\Models\Card\BingoLotRefundFailure;
use App\Domains\Games\Bingo\Models\Card\CardPayment\BingoCardPayment;
use App\Domains\Games\Bingo\Services\Payment\BingoCardPaymentReviewService;
use App\Domains\Games\Bingo\Services\Winner\BingoPrizeReviewService;
use App\Http\Controllers\Controller;
use App\Models\Roles\Commerce;
use App\Models\Roles\Seller;
use App\Models\Roles\Subsidiary;
use App\Services\Roles\Dashboard\NetworkDashboardService;
use App\Services\Roles\RoleUserService;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Revisión de pagos PENDING de ExternalPlayer — ver
 * BingoCardPaymentReviewService para el porqué existe este gate.
 *
 * Quién revisa qué (reviewableSellerUserIds()):
 * - admin/superadmin: todos los pagos.
 * - commerce: solo los de SU red comercial (Commerce::networkUserIds()) —
 *   el dinero de esas ventas es suyo.
 * - subsidiary (agencia): solo los de SUS vendedores; al aprobar, los cartones
 *   ya son jugables (después remite a la comercializadora).
 * - cualquier otro rol (seller, subsidiary, customer…): ninguno.
 *
 * Antes la cola listaba TODOS los pagos de la plataforma y approve/reject no
 * verificaban nada más que el permiso de ruta (games.bingo, que tiene el
 * seller): un vendedor podía aprobar sus propias ventas y saltarse la
 * revisión, y cualquier comercio aprobar/rechazar pagos de otros.
 */
final class BingoCardPaymentReviewController extends Controller
{
    /** Tope de pagos en la cola (se filtra y busca en el cliente). */
    private const MAX_QUEUE = 500;

    public function __construct(
        private readonly BingoCardPaymentReviewService $reviewService,
        private readonly RoleUserService $roleUserService,
    ) {
    }

    public function approve(Request $request, BingoCardPayment $payment) : JsonResponse
    {
        $this->assertCanReview($payment);

        return $this->handleServiceJson(function() use ($request, $payment) {
            $updated = $this->reviewService->approve($payment, $request->input('admin_notes'), $request->boolean('confirm_late'), (string) Auth::id(), $this->reviewerRole());

            return ['data' => $updated];
        });
    }

    /**
     * Listado de pagos PENDING pendientes de revisión (cola de trabajo),
     * ordenado por urgencia: primero las salas que inician antes (las de
     * inicio manual, sin hora, al final) y dentro de cada una el más viejo.
     *
     * Va completa (hasta MAX_QUEUE) para que la tabla filtre y busque en el
     * cliente: es una cola de trabajo, no un histórico.
     */
    public function index(NetworkDashboardService $network) : Response
    {
        $allowed = $this->reviewableSellerUserIds();

        $pending = fn () => BingoCardPayment::query()
            ->where('bingo_card_payments.payment_status', 'PENDING')
            ->when($allowed !== null, fn ($q) => $q->whereIn('bingo_card_payments.seller_user_id', $allowed));

        $payments = $this->pendingPayments($pending, $allowed);

        // Reembolsos con fallos — puramente informativo, complementa la
        // notificación puntual que ya recibe superadmin al abandonar (ver
        // RetryFailedBingoRefundsCommand::notifyAbandonedRefund()). No hay
        // acción manual aquí: el comando programado (cada 5 min, ver
        // routes/console.php) sigue siendo el único mecanismo de reintento.
        // Comercializadora: solo los de su red (el reembolso se acredita al vendedor).
        $refundFailures = $this->refundFailures($network, $allowed);

        // Premios que el pago automático no resuelve solo: solo admin (las
        // acciones van por bingo/prize-review, con games.manage).
        $prizeReviews = $this->prizeReviews($network, $allowed);

        // Pagos aprobados en los últimos días, para poder corregirlos (revertir).
        // La agencia ve la lista (para avisar al comprador) pero no puede revertir.
        $canReverse = $this->reviewerRole() !== 'subsidiary';
        $recentApproved = $this->recentApproved($allowed, $canReverse);

        return Inertia::render('Roles/Admin/BingoCardPayments/Index', [
            'title' => 'Pagos de Bingo pendientes de revisión',
            'payments' => $payments,
            'recentApproved' => $recentApproved,
            'refundFailures' => $refundFailures,
            'prizeReviews' => $prizeReviews,
            // Regla editable solo por la comercializadora (la suya); admin ve la de cada fila.
            'policy' => $this->ownCommerce()?->pending_payment_policy,
            'summary' => [
                'total' => $total = $pending()->count(),
                // Moneda principal + "N más" (nunca se suman monedas distintas).
                'amount' => $network->currencySummary($pending(), 'payment_amount')['amount'],
                'truncated' => $total > self::MAX_QUEUE,
            ],
        ]);
    }

    /**
     * Imagen del comprobante, servida desde el disco privado solo a quien
     * puede revisar ese pago. no-store: no debe quedar en cachés intermedias.
     */
    public function proof(BingoCardPayment $payment) : SymfonyResponse
    {
        $this->assertCanReview($payment);

        $disk = Storage::disk(BingoCardPayment::PROOF_DISK);

        abort_unless($payment->payment_proof && $disk->exists($payment->payment_proof), 404);

        return $disk->response($payment->payment_proof, null, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function reject(Request $request, BingoCardPayment $payment) : JsonResponse
    {
        $this->assertCanReview($payment);

        return $this->handleServiceJson(function() use ($request, $payment) {
            $updated = $this->reviewService->reject($payment, $request->input('admin_notes'), (string) Auth::id(), $this->reviewerRole());

            return ['data' => $updated];
        });
    }

    /**
     * Corrección: la comercializadora (o admin) revierte un pago ya aprobado,
     * p. ej. aprobado por una agencia sin que el dinero llegara. La agencia no
     * puede revertir sus propias aprobaciones.
     */
    public function reverse(Request $request, BingoCardPayment $payment) : JsonResponse
    {
        abort_if($this->reviewerRole() === 'subsidiary', 403);
        $this->assertCanReview($payment);

        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']]);

        return $this->handleServiceJson(function() use ($payment, $data) {
            $updated = $this->reviewService->reverse($payment, $data['reason'], (string) Auth::id(), $this->reviewerRole());

            return ['data' => $updated];
        });
    }

    /**
     * Regla de la comercializadora para los pagos que siguen pendientes
     * cuando inicia el sorteo (BingoPendingPaymentStartService):
     * rechazarlos con reembolso o mantenerlos en revisión.
     */
    public function updatePolicy(Request $request) : JsonResponse
    {
        $commerce = $this->ownCommerce();
        abort_unless($commerce, 403);

        $data = $request->validate([
            'policy' => ['required', Rule::in([Commerce::PENDING_POLICY_REJECT, Commerce::PENDING_POLICY_KEEP])],
        ]);

        return $this->handleServiceJson(function() use ($commerce, $data) {
            $commerce->update(['pending_payment_policy' => $data['policy']]);

            return ['policy' => $commerce->pending_payment_policy];
        });
    }

    private function assertCanReview(BingoCardPayment $payment) : void
    {
        $allowed = $this->reviewableSellerUserIds();

        abort_if($allowed !== null && ! in_array((string) $payment->seller_user_id, $allowed, true), 403);
    }

    private function ownCommerce() : ?Commerce
    {
        $userId = (int) Auth::id();

        return $this->roleUserService->getActiveUserRolePrefix($userId) === 'commerce'
            ? Commerce::where('user_id', $userId)->first()
            : null;
    }

    /** Cola de pagos pendientes (más próxima a iniciar primero), con red del vendedor y regla de la comercializadora. */
    private function pendingPayments(Closure $pending, ?array $allowed) : \Illuminate\Support\Collection
    {
        $items = $pending()
            ->select('bingo_card_payments.*')
            ->leftJoin('bingo_rooms_config as rc', 'rc.room_id', '=', 'bingo_card_payments.room_id')
            ->orderByRaw('CASE WHEN rc.unix_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('rc.unix_date')
            ->orderBy('bingo_card_payments.created_at')
            ->with([
                'room:id,uuid_code,status_id',
                'room.status:id,code,label',
                'room.config:id,room_id,unix_date',
                'seller:id,username,first_name,last_name',
                'externalPlayer:id,first_name,last_name,phone,link,country_id',
                'externalPlayer.country:id,iso_code_2',
                'cardLot:id,card_count,commerce_id',
                'currency',
            ])
            ->limit(self::MAX_QUEUE)
            ->get();

        // Vendedor → agencia/comercializadora, y regla de cada comercializadora.
        $sellers = Seller::whereIn('user_id', $items->pluck('seller_user_id')->filter()->unique())
            ->with(['subsidiary:id,name,commerce_id', 'subsidiary.commerce:id,user_id,name,pending_payment_policy', 'managerCommerce:id,user_id,name,pending_payment_policy'])
            ->get()
            ->keyBy(fn (Seller $s) => (string) $s->user_id);

        $now = now()->timestamp;

        return $items->map(function(BingoCardPayment $p) use ($sellers, $now) {
            $seller = $sellers->get((string) $p->seller_user_id);
            $commerce = $seller?->resolveCommerce();
            $startsAt = $p->room?->config?->unix_date ? (int) $p->room->config->unix_date : null;

            return [
                'id' => (string) $p->id,
                'room_uuid_code' => $p->room?->uuid_code,
                'room_short_code' => $p->room?->uuid_code ? strtoupper(substr((string) $p->room->uuid_code, 0, 8)) : null,
                'room_status' => $p->room?->status?->code,
                'room_status_label' => $p->room?->status?->label ?? $p->room?->status?->code,
                'room_starts_at' => $startsAt ? Carbon::createFromTimestamp($startsAt)->toIso8601String() : null,
                'room_started' => (bool) $p->room?->hasStarted($now),
                'seller_name' => $seller?->name
                    ?: (trim("{$p->seller?->first_name} {$p->seller?->last_name}") ?: $p->seller?->username),
                'seller_network' => $seller?->subsidiary_id ? $seller->subsidiary?->name : null,
                'commerce_name' => $commerce?->name,
                'pending_policy' => $commerce?->pending_payment_policy ?? Commerce::PENDING_POLICY_KEEP,
                'external_player' => $p->externalPlayer ? [
                    'name' => trim("{$p->externalPlayer->first_name} {$p->externalPlayer->last_name}"),
                    'phone' => $p->externalPlayer->phone,
                    'country_iso2' => $p->externalPlayer->country?->iso_code_2,
                    'game_url' => $p->externalPlayer->link ? route('external-players.game', ['link' => $p->externalPlayer->link]) : null,
                ] : null,
                'card_count' => $p->cardLot?->card_count,
                'payment_amount' => (float) $p->payment_amount,
                'currency_code' => $p->currency?->iso_code,
                'amount_label' => $p->currency
                    ? trim(($p->currency->symbol ?? '') . ' ' . $p->currency->formatAmount((float) $p->payment_amount))
                    : number_format((float) $p->payment_amount, 2, ',', '.'),
                'transaction_reference' => $p->transaction_reference,
                // cash → sin comprobante: el revisor confirma que recibió el efectivo.
                'payment_method' => $p->payment_method,
                'payment_method_label' => match ($p->payment_method) {
                    'cash', 'seller_cash' => 'Efectivo',
                    'mobile_payment' => 'Pago móvil',
                    'bank_transfer' => 'Transferencia',
                    default => (string) $p->payment_method,
                },
                // Ruta autenticada (proof()), no URL pública del disco.
                'payment_proof_url' => $p->payment_proof ? route('bingo-card-payments.proof', ['payment' => $p]) : null,
                'created_at' => $p->created_at?->toIso8601String(),
                'pending_at_start_at' => $p->pending_at_start_at?->toIso8601String(),
            ];
        })->values();
    }

    /** Premios que el pago automático no resuelve solo: solo admin (las acciones van por bingo/prize-review). */
    private function prizeReviews(NetworkDashboardService $network, ?array $allowed) : \Illuminate\Support\Collection
    {
        return $allowed === null && Auth::user()?->checkPermissionTo('games.manage')
            ? app(BingoPrizeReviewService::class)->pending()->map(fn (array $item) => [
                'id' => (string) $item['prize']->id,
                'room_uuid_code' => $item['prize']->room?->uuid_code,
                'winner' => $item['prize']->externalPlayer
                    ? trim($item['prize']->externalPlayer->first_name . ' ' . $item['prize']->externalPlayer->last_name) . ' (externo)'
                    : (trim(($item['prize']->creatorUser?->first_name ?? '') . ' ' . ($item['prize']->creatorUser?->last_name ?? '')) ?: ($item['prize']->creatorUser?->username ?? '—')),
                'amount_label' => $network->formatAmount((string) $item['prize']->currency_id, (float) $item['prize']->local_amount),
                'prize_status' => $item['prize']->prize_status,
                'reason' => $item['reason'],
                'converted' => (bool) $item['prize']->externalPlayer?->converted_user_id,
                'attempts' => $item['attempts'],
                'last_error' => $item['last_error'],
                'created_at' => $item['prize']->created_at?->toIso8601String(),
            ])->values()
            : collect();
    }

    /** Pagos aprobados en los últimos días, para poder corregirlos (revertir). */
    private function recentApproved(?array $allowed, bool $canReverse) : \Illuminate\Support\Collection
    {
        return BingoCardPayment::query()
            ->where('payment_status', 'APPROVED')
            ->where('processed_at', '>=', now()->subDays(3))
            ->when($allowed !== null, fn ($q) => $q->whereIn('seller_user_id', $allowed))
            ->with(['room:id,uuid_code', 'seller:id,username', 'externalPlayer:id,first_name,last_name,phone,link,country_id', 'externalPlayer.country:id,iso_code_2', 'cardLot:id,card_count', 'currency'])
            ->latest('processed_at')
            ->limit(50)
            ->get()
            ->map(fn (BingoCardPayment $p) => [
                'id' => (string) $p->id,
                'room_short_code' => $p->room?->uuid_code ? strtoupper(substr((string) $p->room->uuid_code, 0, 8)) : null,
                'seller_name' => $p->seller?->username,
                'buyer' => $p->externalPlayer ? trim("{$p->externalPlayer->first_name} {$p->externalPlayer->last_name}") : null,
                'phone' => $p->externalPlayer?->phone,
                'country_iso2' => $p->externalPlayer?->country?->iso_code_2,
                'game_url' => $p->externalPlayer?->link ? route('external-players.game', ['link' => $p->externalPlayer->link]) : null,
                'card_count' => $p->cardLot?->card_count,
                'amount_label' => $p->currency
                    ? trim(($p->currency->symbol ?? '') . ' ' . $p->currency->formatAmount((float) $p->payment_amount))
                    : number_format((float) $p->payment_amount, 2, ',', '.'),
                'reviewed_by_role' => $p->reviewed_by_role,
                'can_reverse' => $canReverse,
                'processed_at' => $p->processed_at?->toIso8601String(),
            ])
            ->values();
    }

    /** Reembolsos con fallos (informativo; el reintento lo hace el comando programado). */
    private function refundFailures(NetworkDashboardService $network, ?array $allowed) : \Illuminate\Support\Collection
    {
        return BingoLotRefundFailure::whereIn('status', ['PENDING', 'ABANDONED'])
            ->when($allowed !== null, fn ($q) => $q->whereIn('user_id', $allowed))
            ->with('room:id,uuid_code')
            ->latest('created_at')
            ->limit(50)
            ->get()
            ->map(fn (BingoLotRefundFailure $f) => [
                'id' => (string) $f->id,
                'room_uuid_code' => $f->room?->uuid_code,
                'amount' => (float) $f->amount,
                'amount_label' => $network->formatAmount($f->currency_id, (float) $f->amount),
                'status' => $f->status,
                'attempts' => $f->attempts,
                'error_message' => $f->error_message,
                'last_attempted_at' => $f->last_attempted_at?->toIso8601String(),
            ])
            ->values();
    }

    /**
     * user_ids de vendedores cuyos pagos puede revisar el usuario actual, o
     * null si puede revisarlos todos (admin/superadmin).
     *
     * @return string[]|null
     */
    private function reviewableSellerUserIds() : ?array
    {
        $userId = (string) Auth::id();

        return match ($this->roleUserService->getActiveUserRolePrefix((int) $userId)) {
            'superadmin', 'admin' => null,
            'commerce' => Commerce::where('user_id', $userId)->first()?->networkUserIds() ?? [],
            // La agencia valida los pagos de SUS vendedores (no los de otras agencias
            // ni los vendedores directos de la comercializadora).
            'subsidiary' => Subsidiary::where('user_id', $userId)->first()?->networkUserIds() ?? [],
            default => [],
        };
    }

    /** Rol con el que revisa el usuario actual (queda en reviewed_by_role). */
    private function reviewerRole() : string
    {
        return match ($prefix = $this->roleUserService->getActiveUserRolePrefix((int) Auth::id())) {
            'superadmin', 'admin' => 'admin',
            default => $prefix,
        };
    }
}
