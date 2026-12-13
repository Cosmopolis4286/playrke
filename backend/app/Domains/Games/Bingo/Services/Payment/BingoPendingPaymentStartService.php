<?php

declare(strict_types=1);

namespace App\Domains\Games\Bingo\Services\Payment;

use App\Domains\Games\Bingo\Models\Card\BingoCardLot;
use App\Domains\Games\Bingo\Models\Card\CardPayment\BingoCardPayment;
use App\Models\Roles\Commerce;
use App\Models\Roles\Seller;
use App\Services\NotificationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pagos de cartón (comprador externo, vía vendedor) que siguen PENDIENTES
 * cerca del inicio del sorteo o cuando ya inició. Mientras están pendientes
 * sus cartones no se ven ni pueden ganar (BingoGameService /
 * BingoWinnerDetectionService), pero el comprador ya pagó.
 *
 *  1. Aviso previo: al cerrar la venta del vendedor (alertMinutes() antes
 *     del inicio, ya no entran pagos nuevos) se avisa a la comercializadora
 *     que revisa (una vez por pago).
 *  2. Al iniciar: cada pago pendiente se marca (pending_at_start_at) y se
 *     aplica la regla de la comercializadora de la red del vendedor
 *     (commerces.pending_payment_policy):
 *       - reject_refund: se rechaza con reembolso (mismo camino que el
 *         rechazo manual: anula los cartones y el vendedor devuelve el dinero);
 *       - keep_review:  sigue en la cola, marcado "pendiente tras el inicio";
 *         aprobarlo exige confirmar que el comprador ya perdió bolas.
 *
 * Idempotente: cada paso solo toca pagos sin su marca. Lo ejecuta
 * HandlePendingBingoPaymentsAtStartCommand cada minuto.
 */
final class BingoPendingPaymentStartService
{
    public const AUTO_REJECT_NOTE = 'Rechazado automáticamente: el sorteo inició sin que se aprobara el pago.';
    /** Solo se avisa del inicio si la sala inició hace menos de esto. */
    private const NOTIFY_STARTED_WITHIN_SECONDS = 3600;

    public function __construct(
        private readonly BingoCardPaymentReviewService $review,
        private readonly NotificationService $notifications,
    ) {
    }

    /** Mismo corte que la venta del vendedor (BingoCardGenerateService::sellerSalesCutoffMinutes). */
    public function alertMinutes() : int
    {
        return max(1, (int) config('app.bingo_seller_sales_cutoff_minutes', 5));
    }

    /** Aviso previo a la comercializadora: su sala está por iniciar con pagos sin revisar. */
    public function alertUpcoming(int $now) : int
    {
        $payments = $this->pending()
            ->whereNull('start_alert_sent_at')
            ->whereNull('pending_at_start_at')
            ->whereHas('room', fn (Builder $r) => $r
                ->whereHas('status', fn ($s) => $s->where('code', 'ACTIVE'))
                ->whereHas('config', fn ($c) => $c->whereBetween('unix_date', [$now, $now + $this->alertMinutes() * 60])))
            ->with(['room:id,uuid_code', 'room.config:id,room_id,unix_date'])
            ->get();

        $notifiedPaymentIds = [];
        foreach ($this->groupByReviewer($payments) as $reviewerUserId => $byRoom) {
            foreach ($byRoom as $roomPayments) {
                $room = $roomPayments->first()->room;
                $minutes = max(1, (int) ceil(((int) $room->config->unix_date - $now) / 60));
                $sent = $this->notify(
                    $reviewerUserId,
                    'Pagos por revisar antes del sorteo',
                    "La sala #{$room->uuid_code} inicia en {$minutes} min y tiene {$roomPayments->count()} pago(s) sin revisar. "
                    . 'Si no los apruebas, esos compradores no podrán jugar.',
                );

                if ($sent) {
                    $notifiedPaymentIds = array_merge($notifiedPaymentIds, $roomPayments->pluck('id')->all());
                }
            }
        }

        // La agencia también valida los pagos de sus vendedores: se le avisa a ella
        // además de a la comercializadora. No cuenta para marcar el aviso como enviado
        // (el aviso "oficial" es el de la comercializadora, que aplica la política).
        $byAgency = [];
        foreach ($payments as $payment) {
            if (in_array((string) $payment->id, $notifiedPaymentIds, true) && ($agency = $this->agencyUserId($payment)) !== null) {
                $byAgency[$agency][(string) $payment->room_id][] = $payment;
            }
        }
        foreach ($byAgency as $agencyUserId => $byRoom) {
            foreach ($byRoom as $roomPayments) {
                $room = $roomPayments[0]->room;
                $minutes = max(1, (int) ceil(((int) $room->config->unix_date - $now) / 60));
                $this->notify(
                    $agencyUserId,
                    'Pagos por validar antes del sorteo',
                    "La sala #{$room->uuid_code} inicia en {$minutes} min y {$this->countLabel(count($roomPayments))} de tus vendedores sin validar. "
                    . 'Si no los apruebas, esos compradores no podrán jugar.',
                );
            }
        }

        // Marcar únicamente pagos cuyo aviso se entregó. Si el servicio de
        // notificaciones falla, el cron del siguiente minuto debe reintentarlo.
        // Los pagos sin comercializadora revisora también quedan pendientes en
        // lugar de descartarse silenciosamente.
        if ($notifiedPaymentIds !== []) {
            BingoCardPayment::whereIn('id', array_unique($notifiedPaymentIds))
                ->whereNull('start_alert_sent_at')
                ->update(['start_alert_sent_at' => now()]);
        }

        return count(array_unique($notifiedPaymentIds));
    }

    /** @return array{rejected: int, kept: int, failed: int} */
    public function handleStarted(int $now) : array
    {
        // Iniciada = ya en juego/terminada, o su hora programada ya pasó.
        $payments = $this->pending()
            ->whereNull('pending_at_start_at')
            ->whereHas('room', fn (Builder $r) => $r->where(fn ($q) => $q
                ->whereHas('status', fn ($s) => $s->whereIn('code', ['IN_PROGRESS', 'FINISHED']))
                ->orWhereHas('config', fn ($c) => $c->whereNotNull('unix_date')->where('unix_date', '<=', $now))))
            ->with(['room:id,uuid_code', 'room.config:id,room_id,unix_date'])
            ->get();

        $result = ['rejected' => 0, 'kept' => 0, 'failed' => 0];

        $this->flagWithoutReviewer($payments);

        foreach ($this->groupByReviewer($payments) as $reviewerUserId => $byRoom) {
            $policy = Commerce::where('user_id', $reviewerUserId)->value('pending_payment_policy') ?? Commerce::PENDING_POLICY_KEEP;

            foreach ($byRoom as $roomPayments) {
                $rejected = $kept = $failed = 0;

                foreach ($roomPayments as $payment) {
                    BingoCardPayment::whereKey($payment->id)->update(['pending_at_start_at' => now()]);

                    if ($policy !== Commerce::PENDING_POLICY_REJECT) {
                        $kept++;

                        continue;
                    }

                    try {
                        $this->review->reject($payment->fresh(), self::AUTO_REJECT_NOTE);
                        $rejected++;
                    } catch (Throwable $e) {
                        // Ej. el lote ya tiene un premio: queda en revisión para resolver a mano.
                        $failed++;
                        Log::warning('[BingoPendingPaymentStart] No se pudo rechazar automáticamente', [
                            'payment_id' => (string) $payment->id, 'error' => $e->getMessage(),
                        ]);
                    }
                }

                $result['rejected'] += $rejected;
                $result['kept'] += $kept;
                $result['failed'] += $failed;

                // Salas que iniciaron hace rato (ej. pagos viejos al desplegar
                // esto): se marcan y se aplica la regla, pero sin avisar.
                $room = $roomPayments->first()->room;
                $unixDate = $room?->config?->unix_date;
                if ($unixDate === null || (int) $unixDate >= $now - self::NOTIFY_STARTED_WITHIN_SECONDS) {
                    $this->notify($reviewerUserId, 'Sorteo iniciado con pagos sin revisar', $this->startedMessage($room?->uuid_code, $rejected, $kept, $failed));
                }
            }
        }

        return $result;
    }

    /**
     * Pagos pendientes cuyo vendedor ya no tiene comercializadora resoluble
     * (jerarquía rota o vendedor reasignado): groupByReviewer() los descartaba
     * en silencio, así que ni se rechazaban ni se avisaba a nadie y el
     * comprador quedaba con cartones ocultos para siempre. Se marcan y se abre
     * una alerta de conciliación para que un admin decida.
     *
     * @param Collection<int, BingoCardPayment> $payments
     */
    private function flagWithoutReviewer(Collection $payments) : void
    {
        foreach ($payments as $payment) {
            if ($this->reviewerUserId($payment) !== null) {
                continue;
            }

            BingoCardPayment::whereKey($payment->id)->whereNull('pending_at_start_at')->update(['pending_at_start_at' => now()]);

            app(\App\Services\Platform\FinancialReconciliationService::class)->record(
                type: \App\Models\Platform\FinancialReconciliationItem::TYPE_BINGO_PAYMENT_NO_REVIEWER,
                message: "El pago #{$payment->id} de la sala #{$payment->room_id} sigue pendiente tras iniciar el sorteo y no tiene comercializadora que lo revise: aprobarlo o rechazarlo a mano.",
                amount: (float) $payment->payment_amount,
                currencyId: $payment->currency_id ? (string) $payment->currency_id : null,
                roomId: (string) $payment->room_id,
                lotId: $payment->card_lot_id ? (string) $payment->card_lot_id : null,
                idempotencyKey: "bingo-payment-no-reviewer-{$payment->id}",
                details: ['payment_id' => (string) $payment->id, 'seller_user_id' => (string) $payment->seller_user_id],
            );
        }
    }

    /**
     * Pagos que llevan demasiado tiempo PENDING (aunque la sala aún no inicie):
     * el comprador ya pagó y nadie los revisa. Una sola vez por pago: avisa a la
     * comercializadora y abre una alerta de conciliación para el admin.
     *
     * @return int cantidad de pagos escalados ahora
     */
    public function escalateStale(int $hours) : int
    {
        $escalated = 0;
        $reconciliation = app(\App\Services\Platform\FinancialReconciliationService::class);

        $this->pending()
            ->where('created_at', '<=', now()->subHours(max(1, $hours)))
            ->orderBy('id')
            ->chunkById(100, function($payments) use (&$escalated, $reconciliation, $hours) {
                foreach ($payments as $payment) {
                    $key = "bingo-payment-stale-{$payment->id}";

                    if (\App\Models\Platform\FinancialReconciliationItem::where('idempotency_key', $key)->exists()) {
                        continue;
                    }

                    $reconciliation->record(
                        type: \App\Models\Platform\FinancialReconciliationItem::TYPE_BINGO_PAYMENT_STALE,
                        message: "El pago #{$payment->id} de la sala #{$payment->room_id} lleva más de {$hours} h pendiente de revisión.",
                        amount: (float) $payment->payment_amount,
                        currencyId: $payment->currency_id ? (string) $payment->currency_id : null,
                        roomId: (string) $payment->room_id,
                        lotId: $payment->card_lot_id ? (string) $payment->card_lot_id : null,
                        idempotencyKey: $key,
                        details: ['payment_id' => (string) $payment->id, 'seller_user_id' => (string) $payment->seller_user_id],
                    );

                    $agency = $this->agencyUserId($payment);
                    if ($agency !== null) {
                        $this->notify($agency, 'Pago pendiente de validación', "Tienes un pago de cartones de uno de tus vendedores sin validar desde hace más de {$hours} h. El comprador ya pagó: apruébalo o recházalo.");
                    }

                    $reviewer = $this->reviewerUserId($payment);
                    if ($reviewer !== null) {
                        $this->notify($reviewer, 'Pago pendiente de revisión', "Tienes un pago de cartones sin revisar desde hace más de {$hours} h. El comprador ya pagó: apruébalo o recházalo.");
                    }

                    $escalated++;
                }
            });

        return $escalated;
    }

    /** @return array{alerted: int, rejected: int, kept: int, failed: int} */
    public function run(?int $now = null) : array
    {
        $now ??= now()->timestamp;

        return ['alerted' => $this->alertUpcoming($now)] + $this->handleStarted($now);
    }

    /**
     * Agrupa por comercializadora que revisa (la de la red del vendedor) y sala.
     *
     * @param Collection<int, BingoCardPayment> $payments
     *
     * @return array<string, Collection<string, Collection<int, BingoCardPayment>>>
     */
    private function groupByReviewer(Collection $payments) : array
    {
        $grouped = [];

        foreach ($payments as $payment) {
            $reviewer = $this->reviewerUserId($payment);
            if ($reviewer === null) {
                continue;
            }
            $grouped[$reviewer][(string) $payment->room_id][] = $payment;
        }

        return array_map(
            fn (array $byRoom) => collect($byRoom)->map(fn (array $list) => collect($list)),
            $grouped,
        );
    }

    private function notify(string|int $userId, string $title, string $message) : bool
    {
        $userId = (string) $userId;

        try {
            $this->notifications->create($userId, 'GAME_ALERT', $title, $message, ['url' => '/bingo/card-payments']);

            return true;
        } catch (Throwable $e) {
            Log::warning('[BingoPendingPaymentStart] No se pudo notificar; el aviso seguirá pendiente para reintento', ['user_id' => $userId, 'error' => $e->getMessage()]);

            return false;
        }
    }

    private function pending() : Builder
    {
        return BingoCardPayment::query()
            ->where('payment_status', 'PENDING')
            ->whereNotNull('card_lot_id');
    }

    /** user_id de la agencia del vendedor, o null si vende directo a la comercializadora. */
    private function agencyUserId(BingoCardPayment $payment) : ?string
    {
        $subsidiaryId = Seller::where('user_id', $payment->seller_user_id)->value('subsidiary_id');
        $userId = $subsidiaryId ? \App\Models\Roles\Subsidiary::whereKey($subsidiaryId)->value('user_id') : null;

        return $userId ? (string) $userId : null;
    }

    private function countLabel(int $count) : string
    {
        return $count === 1 ? 'tiene 1 pago' : "tiene {$count} pagos";
    }

    /** user_id de la comercializadora de la red del vendedor (snapshot del lote, o la actual). */
    private function reviewerUserId(BingoCardPayment $payment) : ?string
    {
        $commerceId = BingoCardLot::whereKey($payment->card_lot_id)->value('commerce_id');
        if ($commerceId) {
            $userId = Commerce::whereKey($commerceId)->value('user_id');
            if ($userId) {
                return (string) $userId;
            }
        }

        $commerce = Seller::where('user_id', $payment->seller_user_id)->first()?->resolveCommerce();

        return $commerce?->user_id ? (string) $commerce->user_id : null;
    }

    private function startedMessage(?string $roomCode, int $rejected, int $kept, int $failed) : string
    {
        $parts = [];
        if ($rejected) {
            $parts[] = "{$rejected} rechazado(s) con reembolso — el vendedor debe devolver el dinero";
        }
        if ($kept) {
            $parts[] = "{$kept} siguen en revisión — si los apruebas, el comprador ya perdió las bolas cantadas";
        }
        if ($failed) {
            $parts[] = "{$failed} no se pudieron rechazar (tienen premio) y quedan en revisión";
        }

        return "La sala #{$roomCode} inició con pagos sin revisar: " . implode('; ', $parts) . '.';
    }
}
