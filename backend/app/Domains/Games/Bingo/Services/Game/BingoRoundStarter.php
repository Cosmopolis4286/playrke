<?php

namespace App\Domains\Games\Bingo\Services\Game;

use App\Domains\Games\Bingo\Models\Card\CardPayment\BingoCardPayment;
use App\Domains\Games\Bingo\Models\Card\CardPrize\BingoCardPrize;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Round\BingoRound;
use App\Models\Games\Common\Utils\GameStatus;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Prepara la ronda que va a sortearse: elige (o crea) la ronda activa y, en una transacción con la sala bloqueada,
 * deja sala y ronda en IN_PROGRESS. Extraído de BingoDrawService::runDraw.
 */
final class BingoRoundStarter
{
    /**
     * @return BingoRound|array<string, mixed> la ronda lista para sortear, o el resultado final si no hay nada que sortear
     */
    public function prepare(BingoRoom $room) : BingoRound|array
    {
        $roomId = $room->id;

        // 1. Resolver ronda activa, crear si no existe
        $round = BingoRound::where('room_id', (string) $roomId)
            ->whereIn('status', ['ACTIVE', 'IN_PROGRESS'])
            ->orderBy('round')
            ->first();

        // Si no hay ronda ACTIVE/IN_PROGRESS pero ya existen rondas FINISHED, la sala
        // completó su sorteo (con o sin ganador) y no debe volver a sortear — esto
        // pasaba cuando el cron bingo:start-pending-draws seguía despachando la sala
        // porque closeRoomIfFinalRound() no logró cerrarla (p.ej. falta el GameStatus
        // 'FINISHED'), generando un BingoCardPrize y un pago nuevos en cada corrida.
        if (! $round && BingoRound::where('room_id', (string) $roomId)->where('status', 'FINISHED')->exists()) {
            Log::warning('[BingoDrawService] Sorteo ya completado — se omite re-sorteo', ['room_id' => $roomId]);

            return ['success' => true, 'room_id' => $roomId, 'total_chips' => 0, 'winner' => null, 'alreadyFinished' => true];
        }

        // Pausa entre rondas (scheduleNextRound): la ronda siguiente no arranca
        // antes de su start_time aunque el cron despache el sorteo antes.
        if ($round && $round->status === 'ACTIVE' && (int) $round->round > 1
            && $round->start_time && $round->start_time->isFuture()) {
            return ['success' => true, 'room_id' => $roomId, 'total_chips' => 0, 'winner' => null, 'waiting_next_round' => true];
        }

        if (! $round) {
            $round = BingoRound::where('room_id', (string) $roomId)
                ->orderBy('round')
                ->first();
        }

        if (! $round) {
            $config = $room->relationLoaded('config') ? $room->config : $room->load('config')->config;
            if (! $config) {
                throw new DomainException('La sala no tiene configuración ni rondas.');
            }
            $defaultPattern = \App\Domains\Games\Bingo\Models\Pattern\BingoPattern::where('default_pattern', 'Y')->first()
                ?? \App\Domains\Games\Bingo\Models\Pattern\BingoPattern::first();
            if (! $defaultPattern) {
                throw new DomainException('No hay patrones de bingo configurados.');
            }
            $round = BingoRound::create([
                'room_id' => (string) $roomId,
                'room_config_id' => (string) $config->id,
                'round' => 1,
                'bingo_pattern_id' => (string) $defaultPattern->id,
                'prize_type' => 'PCT',
                'status' => 'ACTIVE',
            ]);
        }

        // Persistir el inicio antes de emitir la primera ficha. La sala y la ronda
        // cambian dentro de la misma transacción, incluso al recuperar un sorteo que
        // quedó IN_PROGRESS en la ronda pero ACTIVE en la sala por datos históricos.
        DB::transaction(function() use ($roomId, $round) {
            // El lock de la sala es el mutex del ciclo de vida: edición,
            // eliminación y comienzo del sorteo adquieren primero esta misma fila.
            $lockedRoom = BingoRoom::whereKey((string) $roomId)
                ->with('status')
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($lockedRoom->status?->code, ['ACTIVE', 'IN_PROGRESS'], true)) {
                throw new DomainException(
                    "No se puede iniciar el sorteo de la sala {$roomId} desde el estado {$lockedRoom->status?->code}.",
                );
            }

            $inProgressStatusId = GameStatus::codeToId('IN_PROGRESS');
            if (! $inProgressStatusId) {
                throw new DomainException('No existe GameStatus con code=IN_PROGRESS.');
            }

            // Mantener el orden de locks de approve()/claimCardWin(): primero
            // pagos pendientes y después la ronda. El lock de la sala ya serializa
            // a los workers de esta sala, por lo que el estado leído del modelo sirve
            // para decidir si hay que adquirir los locks de pagos en este inicio.
            if ($round->status !== 'IN_PROGRESS') {
                BingoCardPayment::where('room_id', (string) $roomId)
                    ->where('payment_status', 'PENDING')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get(['id']);
            }

            $lockedRound = BingoRound::whereKey($round->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedRound->status !== 'IN_PROGRESS') {
                $lockedRound->forceFill([
                    'status' => 'IN_PROGRESS',
                    'start_time' => $lockedRound->start_time ?? now(),
                ])->save();
            }

            // Estado global definitivo desde la primera ronda. Se conserva durante
            // todas las rondas siguientes y cualquier reintento del worker.
            if ($lockedRoom->status?->code === 'ACTIVE') {
                $lockedRoom->forceFill(['status_id' => $inProgressStatusId])->save();
            }

            $round->refresh();
        });

        return $round;
    }
}
