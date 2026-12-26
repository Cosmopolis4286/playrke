<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Wallet\Models\WalletMovement;
use App\Domains\Wallet\Services\WalletService;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Reembolsa la entrada pagada por cada participante confirmado de una sala
 * de Trivia. Los reembolsos son idempotentes para permitir reintentos seguros.
 */
class TriviaRoomRefundService
{
    public function __construct(
        private readonly WalletService $walletService,
        private readonly NotificationService $notificationService,
    ) {
    }

    /**
     * Reembolsa a los participantes de una sala en 'cancelling' y la cierra
     * como 'cancelled'. Si un reembolso falla, la sala queda en 'cancelling' y
     * trivia:cancel-stale-rooms la reintenta (los reembolsos son idempotentes).
     *
     * @return int cantidad de reembolsos nuevos aplicados
     */
    public function cancelWithRefund(TriviaRoom $room, string $reasonMessage) : int
    {
        $refunded = $this->refundConfirmedParticipants($room, $reasonMessage);

        DB::connection('pgsql_trivia')->transaction(function() use ($room) {
            $locked = TriviaRoom::lockForUpdate()->find($room->id);
            if ($locked && $locked->status === 'cancelling') {
                $locked->update(['status' => 'cancelled', 'ended_at' => now()]);
            }
        });

        return $refunded;
    }

    public function refundConfirmedParticipants(TriviaRoom $room, string $reasonMessage) : int
    {
        $participants = DB::connection('pgsql_trivia')
            ->table('trivia_participants')
            ->where('room_id', (string) $room->id)
            ->whereNull('deleted_at')
            ->whereIn('status', ['confirmed', 'registered'])
            ->where('paid_amount', '>', 0)
            ->get();

        $refundedCount = 0;
        $failures = [];

        foreach ($participants as $participant) {
            // Un participante que no se puede reembolsar (sin wallet, sin movimiento original) no frena a los demás:
            // se siguen reembolsando y al final se avisa con el error, para que la sala quede en `cancelling` y se
            // reintente solo lo que falta (cada reembolso es idempotente).
            try {
                DB::transaction(function() use ($room, $participant, $reasonMessage, &$refundedCount) {
                    $wallet = $this->walletService->findActiveWallet(
                        (string) $participant->user_id,
                        (string) $participant->paid_currency_id,
                    );

                    if (! $wallet) {
                        Log::warning('[TriviaRoomRefundService] Wallet no disponible para reembolso — la sala no debe finalizar su cancelación', [
                            'room_id' => $room->id,
                            'user_id' => $participant->user_id,
                        ]);

                        throw new RuntimeException("No hay wallet activa para reembolsar al participante {$participant->user_id} de la sala {$room->id}.");
                    }

                    // Identificar el gasto exacto para conservar la separación entre
                    // bonus_balance y saldo retirable. Sin el movimiento original no
                    // se puede inferir la porción de bono de forma segura: fallar y
                    // dejar la sala en cancelling es preferible a convertir bono en
                    // dinero retirable.
                    $originalEntry = WalletMovement::where('user_id', $participant->user_id)
                        ->where('type', WalletMovement::TYPE_TRIVIA_ENTRY)
                        ->where('amount', $participant->paid_amount)
                        ->where('metadata->room_id', (string) $room->id)
                        ->latest('created_at')
                        ->first();

                    if (! $originalEntry || ! array_key_exists('bonus_amount', $originalEntry->metadata ?? [])) {
                        Log::error('[TriviaRoomRefundService] No se encontró el movimiento original completo; se detiene el reembolso', [
                            'room_id' => $room->id,
                            'user_id' => $participant->user_id,
                            'paid_amount' => (float) $participant->paid_amount,
                        ]);

                        throw new RuntimeException("No se pudo verificar la composición de la entrada del participante {$participant->user_id} en la sala {$room->id}.");
                    }

                    $bonusPortion = (float) $originalEntry->metadata['bonus_amount'];

                    $movement = $this->walletService->recordRefund(
                        wallet: $wallet,
                        amount: (float) $participant->paid_amount,
                        gameId: (string) $room->id,
                        description: "Reembolso Trivia: sala {$room->title} ({$room->code})",
                        bonusPortion: $bonusPortion,
                        idempotencyKey: "trivia_refund:{$room->id}:{$participant->user_id}",
                    );

                    // Notificar y contar únicamente cuando se creó el movimiento.
                    if ($movement->wasRecentlyCreated) {
                        $this->notificationService->create(
                            userId: (string) $participant->user_id,
                            type: 'SYSTEM',
                            title: '↩️ Trivia cancelada — reembolso aplicado',
                            message: $reasonMessage,
                            data: [
                                'room_id' => (string) $room->id,
                                'room_code' => $room->code,
                                'amount' => (float) $participant->paid_amount,
                            ],
                        );

                        $refundedCount++;
                    }
                });
            } catch (Throwable $e) {
                $failures[] = (string) $participant->user_id;
                Log::error('[TriviaRoomRefundService] Reembolso fallido; se continúa con los demás participantes', [
                    'room_id' => (string) $room->id,
                    'user_id' => (string) $participant->user_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($failures !== []) {
            throw new RuntimeException(sprintf('No se pudo reembolsar a %d participante(s) de la sala %s (%s); %d ya reembolsado(s).', count($failures), $room->id, implode(', ', array_slice($failures, 0, 5)), $refundedCount));
        }

        return $refundedCount;
    }

    /**
     * @return int cantidad de reembolsos nuevos aplicados
     */
    /**
     * Devuelve la entrada de un jugador que sale del lobby antes de empezar.
     *
     * Usa la misma clave que el reembolso por inscripción fallida (`trivia_join_refund:{movimiento}`):
     * es idempotente por cobro y hace que, si el jugador vuelve a entrar, se le cobre de nuevo en vez de
     * reutilizar una entrada ya devuelta. Nunca lanza: si falla se registra y la entrada queda anotada
     * para revisión manual.
     */
    public function refundLeavingParticipant(string $roomId, string $playerId) : bool
    {
        try {
            $participant = DB::connection('pgsql_trivia')
                ->table('trivia_participants')
                ->where('room_id', $roomId)
                ->where('user_id', $playerId)
                ->whereNull('deleted_at')
                ->where('paid_amount', '>', 0)
                ->first();

            if (! $participant) {
                return false;
            }

            $room = TriviaRoom::find($roomId);
            $wallet = $this->walletService->findActiveWallet($playerId, (string) $participant->paid_currency_id);
            $entry = WalletMovement::where('user_id', $playerId)
                ->where('type', WalletMovement::TYPE_TRIVIA_ENTRY)
                ->where('metadata->room_id', $roomId)
                ->latest('created_at')
                ->first();

            if (! $room || ! $wallet || ! $entry) {
                throw new RuntimeException('No se encontró la wallet o el cobro original de la entrada.');
            }

            $movement = $this->walletService->recordRefund(
                wallet: $wallet,
                amount: (float) $participant->paid_amount,
                gameId: $roomId,
                description: "Reembolso Trivia: saliste de la sala {$room->title} ({$room->code})",
                bonusPortion: (float) ($entry->metadata['bonus_amount'] ?? 0),
                idempotencyKey: "trivia_join_refund:{$entry->id}",
            );

            DB::connection('pgsql_trivia')->table('trivia_participants')
                ->where('id', $participant->id)
                ->update(['paid_amount' => 0, 'paid_amount_usd' => 0, 'updated_at' => now()]);

            if ($movement->wasRecentlyCreated) {
                $this->notificationService->create(
                    userId: $playerId,
                    type: 'SYSTEM',
                    title: '↩️ Saliste de la sala — entrada devuelta',
                    message: "Se te devolvió la entrada de la sala '{$room->title}' ({$room->code}).",
                    data: ['room_id' => $roomId, 'room_code' => $room->code, 'amount' => (float) $participant->paid_amount],
                );
            }

            return true;
        } catch (Throwable $e) {
            Log::critical('[TriviaRoomRefundService] No se pudo devolver la entrada al salir del lobby: revisar a mano.', [
                'room_id' => $roomId,
                'user_id' => $playerId,
                'exception' => $e,
            ]);

            return false;
        }
    }
}
