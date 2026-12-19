<?php

declare(strict_types=1);

namespace App\Domains\Games\Bingo\Services\Game;

use App\Domains\Games\Bingo\Models\Draw\BingoDraw;
use App\Domains\Games\Bingo\Models\Pattern\BingoPattern;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Round\BingoRound;
use App\Services\Jackpot\JackpotLedgerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Decide y registra la entrega del jackpot progresivo al ganador de una ronda.
 *
 * Regla: si la sala aporta a un tipo de jackpot activo con award_max_balls
 * definido, el cartón que completa el patrón FULL HOUSE ("ALL") con ese número
 * de bolas o menos se lleva el pozo, que se SUMA al premio normal de la ronda y
 * se paga por el mismo camino (BingoPrizePayoutService: wallets, compradores
 * externos retenidos, reintentos, auditoría).
 *
 * Nunca debe impedir registrar al ganador: cualquier fallo se contiene en un
 * savepoint y la ronda se paga sin jackpot (queda en el log para conciliar).
 */
final class BingoJackpotService
{
    public function __construct(private readonly JackpotLedgerService $ledger)
    {
    }

    /**
     * Intenta entregar el pozo. Llamar DENTRO de la transacción que crea el premio.
     *
     * @return float USD entregados (0 si no aplica o falló)
     */
    public function awardForWin(
        BingoRoom $room,
        BingoRound $round,
        BingoPattern $pattern,
        string $cardId,
        int $lastDrawId,
        int $shareCount,
        bool $isLuckyWinner,
    ) : float {
        try {
            $config = $room->config;
            $type = $config?->jackpotType;

            if (
                $isLuckyWinner
                || $room->isDemo()
                || ! $type
                || $type->status !== 'ACTIVE'
                || ! $type->award_max_balls
                || strtoupper(trim((string) $pattern->boxes)) !== 'ALL'
            ) {
                return 0.0;
            }

            $balls = BingoDraw::where('round_id', (string) $round->id)->where('id', '<=', $lastDrawId)->count();
            if ($balls === 0 || $balls > (int) $type->award_max_balls) {
                return 0.0;
            }

            $roundKey = 'bingo-jackpot-award:' . $round->id;

            // Savepoint: un fallo del jackpot no contamina la transacción del premio.
            return DB::transaction(fn () => $this->ledger->award(
                jackpotTypeId: (string) $type->id,
                idempotencyKey: $roundKey . ':' . $cardId,
                roundKey: $roundKey,
                shareCount: $shareCount,
                roomId: (string) $room->id,
                description: "Jackpot entregado – Sala #{$room->uuid_code}, ronda {$round->round}",
                metadata: ['card_id' => $cardId, 'balls' => $balls, 'share_count' => $shareCount],
            ));
        } catch (Throwable $e) {
            Log::error('[BingoJackpotService] No se pudo entregar el jackpot; la ronda se paga sin él', [
                'room_id' => (string) $room->id,
                'round_id' => (string) $round->id,
                'card_id' => $cardId,
                'error' => $e->getMessage(),
            ]);

            return 0.0;
        }
    }
}
