<?php

declare(strict_types=1);

namespace App\Domains\Games\Bingo\Services\Payment;

use App\Domains\Games\Bingo\Exceptions\Card\BingoCardPaymentException;
use App\Domains\Games\Bingo\Jobs\BingoCardLotRefundJob;
use App\Domains\Games\Bingo\Models\Card\BingoCard;
use App\Domains\Games\Bingo\Models\Card\BingoCardLot;
use App\Domains\Games\Bingo\Models\Card\BingoLotRefundFailure;
use App\Domains\Games\Bingo\Models\Card\CardPayment\BingoCardPayment;
use App\Domains\Games\Bingo\Models\Card\CardPrize\BingoCardPrize;
use App\Services\NotificationService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Revisión admin de pagos de cartones de ExternalPlayer (comprador sin
 * cuenta, vía vendedor). Antes de este servicio, BingoCardGenerationService::
 * createCardPayment() marcaba estos pagos COMPLETED automáticamente sin que
 * nadie revisara el comprobante — el vendedor "decía que cobró" y el sistema
 * lo daba por bueno. Ahora nacen PENDING (ver ese método) y quedan ocultos
 * de "mis cartones" (BingoGameService::getUserCartonsForExternalPlayer())
 * hasta que un admin los apruebe o rechace aquí.
 *
 * Mismo patrón que WalletService::approveDeposit()/rejectDeposit().
 */
final class BingoCardPaymentReviewService
{
    /** Premios que impiden rechazar automáticamente el pago y reembolsar el lote. */
    public const REJECTION_BLOCKING_PRIZE_STATUSES = [
        'waiting',
        'processing',
        'claimed',
        'suspended',
        'disputed',
    ];

    public function __construct(
        private readonly NotificationService $notifications,
    ) {
    }

    /**
     * Aprueba un pago PENDING: los cartones de su lote pasan a ser visibles
     * y jugables de inmediato (no requiere ninguna acción adicional — ya
     * estaban generados, solo estaban ocultos por el filtro de pago pendiente).
     *
     * lockForUpdate() serializa contra reject() concurrente sobre el mismo
     * pago (ej. doble clic, o dos admins procesando la misma cola a la vez)
     * — sin el lock, ambas rutas podían leer 'PENDING' antes de que ninguna
     * comiteara y terminar en un estado inconsistente (pago COMPLETED pero
     * cartones ya CANCELLED por el reject "perdedor", o el reembolso ya
     * despachado pese a que approve() ganó al final).
     *
     * Si el sorteo ya inició, los cartones entran con bolas ya cantadas: se
     * exige $confirmLate (el revisor confirmó que el comprador lo acepta).
     *
     * @throws BingoCardPaymentException
     */
    public function approve(BingoCardPayment $payment, ?string $adminNotes = null, bool $confirmLate = false, ?string $reviewerUserId = null, ?string $reviewerRole = null) : BingoCardPayment
    {
        $approved = DB::transaction(function() use ($payment, $adminNotes, $confirmLate, $reviewerUserId, $reviewerRole) {
            $locked = BingoCardPayment::where('id', $payment->id)->lockForUpdate()->first();

            if (! $locked || $locked->payment_status !== 'PENDING') {
                throw new DomainException('Solo se pueden aprobar pagos en estado PENDING.');
            }

            if (! $locked->card_lot_id) {
                throw new DomainException('Este pago no tiene un lote de cartones asociado.');
            }

            // Un pago pendiente no puede aprobarse después de que el lote haya
            // sido reembolsado/inactivado por cancelación u otra revisión.
            // Mantener el mismo orden de locks que el sorteo y el rechazo: pago → lote.
            $lot = BingoCardLot::where('id', $locked->card_lot_id)
                ->lockForUpdate()
                ->first();

            if (! $lot || $lot->status !== 'ACTIVE') {
                throw new DomainException(
                    'No se puede aprobar este pago: el lote de cartones ya no está activo o fue reembolsado.',
                );
            }

            $hasActiveCards = BingoCard::where('card_lot_id', $locked->card_lot_id)
                ->where('status', BingoCard::STATUS_ACTIVE)
                ->exists();

            if (! $hasActiveCards) {
                throw new DomainException(
                    'No se puede aprobar este pago: el lote no tiene cartones activos.',
                );
            }

            if (! $confirmLate && $locked->room?->hasStarted()) {
                throw BingoCardPaymentException::lateApprovalNeedsConfirmation();
            }

            $locked->update([
                'payment_status' => 'APPROVED',
                'processed_at' => now(),
                'reviewed_by_user_id' => $reviewerUserId,
                'reviewed_by_role' => $reviewerRole,
                'description' => trim(($locked->description ?? '') . ' — Aprobado por ' . $this->reviewerLabel($reviewerRole) . ($adminNotes ? ": {$adminNotes}" : '')),
            ]);

            return $locked->fresh();
        });

        // Fuera de la transacción: el aviso solo sale si la aprobación comiteó.
        $this->notifySeller($approved, 'APPROVED', $adminNotes);

        return $approved;
    }

    /**
     * Rechaza un pago PENDING: el vendedor ya cobró en efectivo fuera de
     * banda antes de esta revisión (por eso los cartones ya existen), así
     * que rechazar no es "cancelar una compra que nunca ocurrió" — es
     * "el comprobante no es válido, hay que reembolsar y anular los
     * cartones". Cancela el lote/cartones y dispara el mismo
     * BingoCardLotRefundJob que ya usa la cancelación de sala completa
     * (acredita al vendedor — quien debe devolver el dinero en efectivo al
     * comprador real, ver ese job para el porqué no puede ir directo al
     * ExternalPlayer, que no tiene wallet propia).
     *
     * Antes de cancelar+reembolsar, verifica que ningún cartón del lote
     * tenga ya un premio en curso, pagado o en disputa
     * (waiting/processing/claimed/suspended/disputed) —
     * sin este check, un admin que revisa la cola tarde (después de que el
     * sorteo ya corrió y pagó un premio de ese lote) dispararía un
     * reembolso del sale_amount COMPLETO del lote además del premio ya
     * acreditado: el jugador cobra el premio Y el vendedor recibe de vuelta
     * el 100% de lo pagado por el lote entero, incluido el cartón ganador.
     * En ese caso el rechazo queda bloqueado — requiere resolución manual
     * (contactar al vendedor/comprador) en vez de automatizarse.
     */
    public function reject(BingoCardPayment $payment, ?string $adminNotes = null, ?string $reviewerUserId = null, ?string $reviewerRole = null) : BingoCardPayment
    {
        $updated = DB::transaction(function() use ($payment, $adminNotes, $reviewerUserId, $reviewerRole) {
            $locked = BingoCardPayment::where('id', $payment->id)->lockForUpdate()->first();

            if (! $locked || $locked->payment_status !== 'PENDING') {
                throw new DomainException('Solo se pueden rechazar pagos en estado PENDING.');
            }

            if (! $locked->card_lot_id) {
                throw new DomainException('Este pago no tiene un lote de cartones asociado.');
            }

            $hasActivePrize = BingoCardPrize::where('card_lot_id', $locked->card_lot_id)
                ->whereIn('prize_status', self::REJECTION_BLOCKING_PRIZE_STATUSES)
                ->exists();

            if ($hasActivePrize) {
                throw new DomainException(
                    'Este lote ya tiene un premio en curso o pagado — no se puede rechazar automáticamente. '
                    . 'Resuelve manualmente el reembolso para no duplicar el pago del premio.',
                );
            }

            $locked->update([
                'payment_status' => 'REJECTED',
                'processed_at' => now(),
                'reviewed_by_user_id' => $reviewerUserId,
                'reviewed_by_role' => $reviewerRole,
                'description' => trim(($locked->description ?? '') . ' — Rechazado por ' . $this->reviewerLabel($reviewerRole) . ($adminNotes ? ": {$adminNotes}" : '')),
            ]);

            BingoCard::where('card_lot_id', $locked->card_lot_id)
                ->where('status', BingoCard::STATUS_ACTIVE)
                ->update(['status' => BingoCard::STATUS_CANCELLED]);

            return $locked->fresh();
        });

        $this->dispatchRefund($updated);

        $this->notifySeller($updated, 'REJECTED', $adminNotes);

        return $updated;
    }

    /**
     * Revierte un pago APPROVED (corrección de la comercializadora/admin cuando
     * una agencia aprobó por error o el dinero nunca llegó): anula los cartones
     * y reembolsa el lote igual que un rechazo. Se bloquea si el lote ya tiene
     * un premio en curso o pagado, para no duplicar dinero.
     *
     * El saldo de la agencia (AgencyRemittanceService::balances) solo cuenta pagos
     * APPROVED, así que la reversión reduce lo que debe remitir.
     */
    public function reverse(BingoCardPayment $payment, string $reason, ?string $reviewerUserId = null, ?string $reviewerRole = null) : BingoCardPayment
    {
        $updated = DB::transaction(function() use ($payment, $reason, $reviewerUserId, $reviewerRole) {
            $locked = BingoCardPayment::where('id', $payment->id)->lockForUpdate()->first();

            if (! $locked || $locked->payment_status !== 'APPROVED') {
                throw new DomainException('Solo se pueden revertir pagos en estado APPROVED.');
            }

            if (! $locked->card_lot_id) {
                throw new DomainException('Este pago no tiene un lote de cartones asociado.');
            }

            $hasActivePrize = BingoCardPrize::where('card_lot_id', $locked->card_lot_id)
                ->whereIn('prize_status', self::REJECTION_BLOCKING_PRIZE_STATUSES)
                ->exists();

            if ($hasActivePrize) {
                throw new DomainException(
                    'Este lote ya tiene un premio en curso o pagado — no se puede revertir automáticamente. '
                    . 'Resuelve manualmente el reembolso para no duplicar el pago del premio.',
                );
            }

            $locked->update([
                'payment_status' => 'REJECTED',
                'processed_at' => now(),
                'reviewed_by_user_id' => $reviewerUserId,
                'reviewed_by_role' => $reviewerRole,
                'description' => trim(($locked->description ?? '') . ' — Revertido por ' . $this->reviewerLabel($reviewerRole) . ": {$reason}"),
            ]);

            BingoCard::where('card_lot_id', $locked->card_lot_id)
                ->where('status', BingoCard::STATUS_ACTIVE)
                ->update(['status' => BingoCard::STATUS_CANCELLED]);

            return $locked->fresh();
        });

        $this->dispatchRefund($updated);
        $this->notifySeller($updated, 'REJECTED', $reason);

        return $updated;
    }

    /**
     * Encola el reembolso del lote; si el broker falla deja una tarea recuperable.
     */
    private function dispatchRefund(BingoCardPayment $updated) : void
    {
        try {
            BingoCardLotRefundJob::dispatch((string) $updated->card_lot_id, (string) $updated->room_id)
                ->onQueue('bingo-refunds');
        } catch (Throwable $e) {
            // El rechazo y la anulación ya quedaron confirmados en BD. Si el
            // broker no acepta el job, persistir una tarea recuperable para que
            // bingo:retry-failed-refunds pueda volver a despacharla/procesarla.
            // El job es idempotente, así que también tolera un enqueue ambiguo.
            try {
                $lot = BingoCardLot::findOrFail((string) $updated->card_lot_id);

                BingoLotRefundFailure::updateOrCreate(
                    ['lot_id' => (string) $updated->card_lot_id, 'room_id' => (string) $updated->room_id],
                    [
                        'user_id' => (string) $lot->user_id,
                        'currency_id' => (string) $lot->currency_id,
                        'amount' => (float) $lot->sale_amount,
                        'error_message' => 'QUEUE_DISPATCH_FAILED: ' . $e->getMessage(),
                        'status' => 'PENDING',
                        'attempts' => 0,
                        'last_attempted_at' => null,
                        'resolved_at' => null,
                    ],
                );
            } catch (Throwable $persistenceError) {
                Log::critical('[BingoCardPaymentReview] No se pudo encolar ni registrar el reembolso pendiente', [
                    'payment_id' => (string) $updated->id,
                    'lot_id' => (string) $updated->card_lot_id,
                    'dispatch_error' => $e->getMessage(),
                    'persistence_error' => $persistenceError->getMessage(),
                ]);

                throw new RuntimeException(
                    'El pago fue rechazado, pero no se pudo programar ni registrar su reembolso. Requiere intervención.',
                    previous: $persistenceError,
                );
            }

            Log::error('[BingoCardPaymentReview] Reembolso guardado para recuperación tras fallo de cola', [
                'payment_id' => (string) $updated->id,
                'lot_id' => (string) $updated->card_lot_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Avisa al vendedor del resultado de la revisión. Best-effort: un fallo
     * del aviso (BD de notificaciones, broadcast) no revierte la revisión,
     * que ya quedó comiteada — solo se registra.
     */
    private function notifySeller(BingoCardPayment $payment, string $status, ?string $notes) : void
    {
        if (! $payment->seller_user_id) {
            return;
        }

        try {
            $payment->loadMissing(['room:id,uuid_code', 'cardLot:id,card_count', 'currency:id,symbol', 'externalPlayer:id,first_name,last_name']);

            $buyerName = $payment->externalPlayer
                ? trim("{$payment->externalPlayer->first_name} {$payment->externalPlayer->last_name}")
                : null;

            $this->notifications->createBingoSalePaymentReviewedNotification(
                sellerUserId: (string) $payment->seller_user_id,
                status: $status,
                roomUuidCode: (string) ($payment->room?->uuid_code ?? ''),
                cardCount: (int) ($payment->cardLot?->card_count ?? 0),
                amount: (float) $payment->payment_amount,
                currencySymbol: (string) ($payment->currency?->symbol ?? ''),
                buyerName: $buyerName ?: null,
                notes: $notes,
            );
        } catch (Throwable $e) {
            Log::warning('No se pudo notificar al vendedor la revisión del pago de bingo', [
                'payment_id' => (string) $payment->id,
                'status' => $status,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function reviewerLabel(?string $role) : string
    {
        return match ($role) {
            'commerce' => 'la comercializadora',
            'subsidiary' => 'la agencia',
            default => 'admin',
        };
    }
}
