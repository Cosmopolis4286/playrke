<?php

namespace App\Domains\Games\Bingo\Services\Game;

use App\Domains\Games\Bingo\Events\BingoWinnerDeclared;
use App\Domains\Games\Bingo\Models\Card\BingoCard;
use App\Domains\Games\Bingo\Models\Card\BingoCardLot;
use App\Domains\Games\Bingo\Models\Card\CardPayment\BingoCardPayment;
use App\Domains\Games\Bingo\Models\Card\CardPrize\BingoCardPrize;
use App\Domains\Games\Bingo\Models\Pattern\BingoPattern;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Round\BingoRound;
use App\Domains\Games\Bingo\Services\Room\BingoRoomAuditLogger;
use App\Domains\Games\Bingo\Services\Winner\BingoPrizePayoutService;
use App\Domains\Platform\WinEvent\Services\WinEventService;
use App\Models\GameParticipation;
use App\Models\Roles\Player\External\ExternalPlayerParticipation;
use App\Models\User;
use App\Services\Games\GameCompletionService;
use App\Services\User\UserLevelService;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reclamo atómico de un cartón ganador: bajo lock y transacción revalida el cartón y su pago, lo marca WINNER,
 * registra el premio (o retoma uno a medias) y, ya commiteado, emite el aviso, paga y reporta XP/logros.
 * Extraído de BingoDrawService::claimCardWin, que ahora delega aquí.
 */
final class BingoWinnerClaimer
{
    public function __construct(
        private readonly BingoDrawPacing $pacing,
        private readonly BingoDrawPrizeResolver $prizes,
        private readonly BingoPrizePayoutService $prizePayoutService,
        private readonly WinEventService $winEventService,
        private readonly BingoRoomAuditLogger $auditLogger,
        private readonly GameCompletionService $gameCompletionService,
        private readonly UserLevelService $userLevelService,
    ) {
    }

    /**
     * @param Closure|null $onCardWon se invoca justo después de marcar el cartón WINNER (para invalidar cachés del sorteo)
     *
     * Devuelve null si el cartón ya no estaba ACTIVE (otro proceso lo reclamó primero)
     */
    public function claim(
        BingoRoom $room,
        BingoRound $round,
        BingoPattern $pattern,
        string $cardId,
        int $lastDrawId,
        bool $isLuckyWinner = false,
        int $shareCount = 1,
        ?Closure $onCardWon = null,
    ) : ?array {
        // Cartones que completaron el patrón con la MISMA ficha: dividen el
        // premio de la ronda en partes iguales (antes cada uno cobraba el
        // premio completo y la sala pagaba N veces el bote).
        $shareCount = max(1, $shareCount);

        // Pre-cargar prizes FUERA de la transacción para no hacer un SELECT adicional
        // mientras se sostiene un lockForUpdate sobre bingo_cards — reduce la ventana
        // de lock y elimina el riesgo de deadlock si otro proceso edita bingo_round_prizes
        // al mismo tiempo (los dos locks crearían un ciclo InnoDB).
        if (! $round->relationLoaded('prizes')) {
            $round->load('prizes');
        }

        $isDemoRoom = $room->isDemo();

        /** @var array{winnerData: array<string,mixed>, broadcast: array<string,mixed>, wasNewlyCreated: bool, cardPrize: BingoCardPrize}|null $txResult */
        $txResult = DB::transaction(fn () => $this->claimInTransaction($room, $round, $pattern, $cardId, $lastDrawId, $isLuckyWinner, $shareCount, $isDemoRoom, $onCardWon));

        // Broadcast y pago FUERA de la transacción: la fila bingo_card_prizes ya está commitada.
        if ($txResult === null) {
            return null;
        }

        return $this->announceAndPay($room, $round, $txResult, $isDemoRoom, $isLuckyWinner);
    }

    private function announceAndPay(BingoRoom $room, BingoRound $round, array $txResult, bool $isDemoRoom, bool $isLuckyWinner) : array
    {
        $cardPrize = $txResult['cardPrize'];
        $winnerData = $txResult['winnerData'];
        $broadcastWinner = $txResult['broadcast'];

        if ($txResult['wasNewlyCreated']) {
            $this->auditLogger->log($room, BingoRoomAuditLogger::EVENT_PRIZE_CREATED, 'system', 'Premio creado para cartón ganador', [
                'card_prize_id' => (string) $cardPrize->id,
                'winning_card_id' => $winnerData['card_id'],
                'user_id' => $winnerData['user_id'] !== null ? (string) $winnerData['user_id'] : null,
                'external_player_id' => $winnerData['external_player_id'] ?? null,
                'round_id' => (string) $round->id,
                'usd_amount' => $cardPrize->usd_amount,
                'pattern' => $winnerData['pattern'],
            ]);
        }

        broadcast(new BingoWinnerDeclared(
            roomId: $broadcastWinner['roomId'],
            drawId: $broadcastWinner['drawId'],
            winnerId: $broadcastWinner['winnerId'],
            winnerName: $broadcastWinner['winnerName'],
            cardId: $broadcastWinner['cardId'],
            pattern: $broadcastWinner['pattern'],
            prize: $broadcastWinner['prize'],
        ));

        if ($isDemoRoom) {
            // Sala DEMO: ganador simulado. Sin ticker público de ganadores,
            // sin acreditación a la billetera y sin XP/logros.
            if ($txResult['wasNewlyCreated']) {
                $this->auditLogger->log($room, BingoRoomAuditLogger::EVENT_PRIZE_CREATED, 'system', 'Sala DEMO: premio simulado, no se acredita', [
                    'card_prize_id' => (string) $cardPrize->id,
                    'usd_amount' => $cardPrize->usd_amount,
                ]);
            }

            return $winnerData;
        }

        $cardPrize->loadMissing('currency');

        // Los compradores externos no tienen una cuenta pública de usuario:
        // no publicar ganancias atribuibles al vendedor ni exponer datos personales.
        if ($winnerData['user_id'] !== null) {
            try {
                $this->winEventService->reportMoney(
                    userId: (string) $winnerData['user_id'],
                    winnerNameOverride: null,
                    gameSlug: 'bingo',
                    gameName: 'Bingo',
                    amountUsd: $broadcastWinner['prize'],
                    amountLocal: (float) $cardPrize->local_amount,
                    currencyId: $cardPrize->currency_id,
                    sourceReference: (string) $cardPrize->id,
                    metadata: [
                        'room_id' => (string) $cardPrize->room_id,
                        'pattern' => $broadcastWinner['pattern'],
                    ],
                );
            } catch (Throwable $e) {
                Log::error('[BingoDrawService] Error al registrar win event — payout continúa', [
                    'card_prize_id' => $cardPrize->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->prizePayoutService->payout($cardPrize);

        // XP y logros del ganador — falla contenida, no debe afectar el payout ya realizado.
        $this->reportWinnerProgress($cardPrize, $broadcastWinner, $isLuckyWinner);

        return $winnerData;
    }

    private function claimInTransaction(
        BingoRoom $room,
        BingoRound $round,
        BingoPattern $pattern,
        string $cardId,
        int $lastDrawId,
        bool $isLuckyWinner,
        int $shareCount,
        bool $isDemoRoom,
        ?Closure $onCardWon,
    ) : ?array {
        $roundId = (string) $round->id;

        $locked = $this->lockEligibleCard($room, $cardId);
        if ($locked === null) {
            return null;
        }

        /** @var BingoCard $card */
        $card = $locked['card'];
        $buyer = $this->resolveBuyer($card, $locked['payments']);
        if ($buyer === null) {
            return null;
        }

        // Si el cartón ya es WINNER, el premio fue creado en un intento anterior
        // (el job de sorteo murió después del commit de bingo_card_prizes pero
        // antes de completar el payout). Recuperar el premio existente y
        // continuar con el pago en lugar de intentar crear un duplicado
        // (lo que lanzaría Duplicate entry sobre bingo_card_prizes_card_round_unique).
        if ((int) $card->status === BingoCard::STATUS_WINNER) {
            return $this->resumeExistingPrize($room, $round, $pattern, $card, $buyer, $lastDrawId);
        }

        if ((int) $card->status !== BingoCard::STATUS_ACTIVE) {
            // Otro proceso lo reclamó en un estado distinto (cancelled, etc.)
            return null;
        }

        $card->update(['status' => BingoCard::STATUS_WINNER]);
        if ($onCardWon !== null) {
            $onCardWon();
        }

        return $this->createPrize($room, $round, $pattern, $card, $buyer, $lastDrawId, $isLuckyWinner, $shareCount, $isDemoRoom, $roundId);
    }

    private function createPrize(
        BingoRoom $room,
        BingoRound $round,
        BingoPattern $pattern,
        BingoCard $card,
        array $buyer,
        int $lastDrawId,
        bool $isLuckyWinner,
        int $shareCount,
        bool $isDemoRoom,
        string $roundId,
    ) : array {
        $userId = $buyer['userId'];
        $hasExternalPlayer = $buyer['hasExternalPlayer'];

        $prizeAmounts = $this->prizes->resolvePrizeAmounts($room, $round, $card, $shareCount);

        // Jackpot progresivo: si la ronda lo gana (cartón lleno en pocas bolas) el
        // pozo se suma al premio y viaja por el mismo pago. Descuento del pozo y
        // premio se confirman juntos; un fallo del jackpot nunca bloquea al ganador.
        $jackpotUsd = app(BingoJackpotService::class)->awardForWin(
            $room,
            $round,
            $pattern,
            (string) $card->id,
            $lastDrawId,
            $shareCount,
            $isLuckyWinner,
        );
        if ($jackpotUsd > 0) {
            $jackpotLocal = floor($this->prizes->convertToLocal($jackpotUsd, (string) $card->currency_id) * 100) / 100;
            $prizeAmounts['usd_amount'] = round($prizeAmounts['usd_amount'] + $jackpotUsd, 4);
            $prizeAmounts['local_amount'] = round($prizeAmounts['local_amount'] + $jackpotLocal, 2);
        }

        $prize = $prizeAmounts['usd_amount'];

        // prize_type viene del enum canónico de la ronda (PCT/FIXED/OTHER),
        // no del nombre del patrón (string mutable que puede renombrarse).
        $prizeType = match ($round->prize_type) {
            'FIXED' => 'full_house',
            'PCT' => 'serial',
            'OTHER' => 'serial',
            default => 'serial',
        };

        // La identidad económica de una compra externa vive en el pago del
        // lote, no en room_user_id (compartido con el vendedor). Si aparecen
        // varios compradores para el mismo lote, se conserva el premio en
        // revisión sin seleccionar un beneficiario arbitrariamente.
        $cardPrize = BingoCardPrize::create([
            'room_id' => (string) $room->id,
            'creator_user_id' => (string) ($userId ?? $card->creator_user_id),
            'seller_user_id' => $card->seller_user_id ? (string) $card->seller_user_id : null,
            'seller_type' => $card->seller_type,
            'external_player_id' => $buyer['externalPlayerId'],
            'room_user_id' => (string) $card->room_user_id,
            'card_lot_id' => (string) $card->card_lot_id,
            'winning_card_id' => (string) $card->id,
            'currency_id' => (string) $card->currency_id,
            'round_id' => $roundId,
            'status' => 'ACTIVE',
            'prize_type' => $prizeType,
            'winning_pattern' => $pattern->name,
            'usd_amount' => $prizeAmounts['usd_amount'],
            'local_amount' => $prizeAmounts['local_amount'],
            // Sala DEMO (sin dinero real): el premio queda registrado pero
            // cancelado de entrada — ni el pago de abajo ni el comando de
            // reintentos (waiting/processing) lo acreditan nunca.
            'prize_status' => $isDemoRoom ? 'cancelled' : ($hasExternalPlayer ? 'suspended' : 'waiting'),
            'verification_code' => strtoupper(bin2hex(random_bytes(8))),
            'prize_notes' => trim(
                ($shareCount > 1
                    ? "Premio compartido entre {$shareCount} cartones que completaron el patrón con la misma ficha. "
                    : '')
                . ($jackpotUsd > 0 ? 'Incluye jackpot progresivo de US$ ' . number_format($jackpotUsd, 2) . '.' : ''),
            ) ?: null,
        ]);

        // LTV del jugador: premio generado en esta sala (no demo ni externos,
        // cuyo room_user es el del vendedor). Solo métrica.
        if (! $isDemoRoom && ! $hasExternalPlayer && $card->room_user_id && (float) $prizeAmounts['usd_amount'] > 0) {
            try {
                DB::table('bingo_room_users')->where('id', (string) $card->room_user_id)
                    ->update(['prize_won_usd' => DB::raw('prize_won_usd + ' . number_format((float) $prizeAmounts['usd_amount'], 3, '.', ''))]);
            } catch (Throwable $e) {
                Log::warning('[BingoDrawService] No se pudo acumular prize_won_usd', ['error' => $e->getMessage()]);
            }
        }

        Log::info('[BingoDrawService] Premio registrado en bingo_card_prizes', [
            'card_prize_id' => $cardPrize->id,
            'card_id' => $card->id,
            'round_id' => $roundId,
            'round_number' => $round->round,
            'pattern' => $pattern->name,
            'prize_type' => $prizeType,
            'user_id' => $userId,
        ]);

        return $this->payloads($room, $round, $pattern, $card, $cardPrize, $buyer, $prize, $lastDrawId) + ['wasNewlyCreated' => true];
    }

    /**
     * Mantiene el mismo orden de locks que BingoCardPaymentReviewService::reject(): primero pagos y después cartón,
     * y revalida sala, lote y pago bajo esos locks. null = el cartón no es elegible.
     *
     * @return array{card: BingoCard, payments: \Illuminate\Support\Collection}|null
     */
    private function lockEligibleCard(BingoRoom $room, string $cardId) : ?array
    {
        $cardLotId = BingoCard::where('id', $cardId)
            ->where('room_id', (string) $room->id)
            ->value('card_lot_id');

        if (! $cardLotId) {
            return null;
        }

        // Los pagos soft-deleted también cuentan: borrar lógicamente un
        // comprobante PENDING/REJECTED no puede convertirlo en una venta válida.
        $payments = BingoCardPayment::withTrashed()
            ->where('card_lot_id', (string) $cardLotId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $cardLot = BingoCardLot::where('id', (string) $cardLotId)
            ->lockForUpdate()
            ->first();

        $card = BingoCard::where('id', $cardId)
            ->where('room_id', (string) $room->id)
            ->lockForUpdate()
            ->with(['roomUser.user', 'cardLot'])
            ->first();

        if (! $card) {
            return null;
        }

        // Sala anulada (voidStartedDraw) entre la ficha y el reclamo: sin ganadores.
        if ($this->pacing->roomWasCancelled((string) $room->id)) {
            return null;
        }

        // Última barrera de seguridad: no confiar solo en el filtro del caller
        // ni en el cache del sorteo. Revalidar lote y pago bajo los locks tomados.
        if (
            ! $cardLot
            || $cardLot->status !== 'ACTIVE'
            || $payments->contains(fn ($payment) => $payment->payment_status !== 'APPROVED')
        ) {
            Log::warning('[BingoDrawService] Reclamo de cartón no elegible bloqueado', [
                'card_id' => (string) $card->id,
                'card_lot_id' => (string) $cardLotId,
                'lot_status' => $cardLot?->status,
                'payment_statuses' => $payments->pluck('payment_status')->all(),
            ]);

            return null;
        }

        return ['card' => $card, 'payments' => $payments];
    }

    /** Datos del ganador y payload del broadcast, capturados mientras los IDs están en scope. */
    private function payloads(BingoRoom $room, BingoRound $round, BingoPattern $pattern, BingoCard $card, BingoCardPrize $cardPrize, array $buyer, float $prize, int $lastDrawId) : array
    {
        $userId = $buyer['userId'];

        return [
            'winnerData' => [
                'user_id' => $userId !== null ? (int) $userId : null,
                'external_player_id' => $buyer['externalPlayerId'],
                'user_name' => $buyer['userName'],
                'card_id' => (string) $card->id,
                'card_serial' => $card->serial_number,
                'card_prize_id' => (string) $cardPrize->id,
                'prize' => $prize,
                'pattern' => $pattern->name,
                'round' => $round->round,
            ],
            'broadcast' => [
                'roomId' => (int) $room->id,
                'drawId' => $lastDrawId,
                'winnerId' => $userId !== null ? (int) $userId : 0,
                'winnerName' => $buyer['userName'],
                'cardId' => (int) $card->id,
                'pattern' => $pattern->name,
                'prize' => $prize,
            ],
            'cardPrize' => $cardPrize,
        ];
    }

    /**
     * Completa el pago de un premio ya creado (ver announceAndPay) — XP y logros del ganador, con falla contenida.
     */
    private function reportWinnerProgress(BingoCardPrize $cardPrize, array $broadcastWinner, bool $isLuckyWinner) : void
    {
        try {
            $winnerUser = User::find((string) $broadcastWinner['winnerId']);
            if ($winnerUser) {
                $this->gameCompletionService->reportParticipation(
                    user: $winnerUser,
                    game: GameParticipation::GAME_BINGO,
                    won: true,
                    xp: $this->userLevelService->calculateXpReward('game_won'),
                    roomId: (string) $broadcastWinner['roomId'],
                    customContext: ['lucky_winner_last_call' => $isLuckyWinner],
                );
            }
        } catch (Throwable $e) {
            Log::warning('[BingoDrawService] Error al otorgar XP/logros al ganador', [
                'card_prize_id' => $cardPrize->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Quién cobra: comprador externo (sin cuenta) o jugador con cuenta. null = titularidad ambigua, reclamo bloqueado.
     *
     * @return array{userId: int|string|null, userName: string, externalPlayerId: ?string, hasExternalPlayer: bool}|null
     */
    private function resolveBuyer(BingoCard $card, \Illuminate\Support\Collection $payments) : ?array
    {
        $externalPlayerIds = $payments->pluck('external_player_id')->filter()->map(fn ($id) => (string) $id)->unique()->values();
        // La participación conserva la titularidad cuando pagos históricos
        // no guardaron external_player_id.
        $participationIds = ExternalPlayerParticipation::withTrashed()
            ->where('participable_type', BingoCard::class)
            ->where('participable_key', (string) $card->id)
            ->pluck('external_player_id')
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values();
        $externalPlayerIds = $externalPlayerIds->merge($participationIds)->unique()->values();

        if ($externalPlayerIds->count() > 1) {
            Log::error('[BingoDrawService] Cartón asociado a múltiples compradores externos; reclamo bloqueado', [
                'card_id' => (string) $card->id,
                'external_player_ids' => $externalPlayerIds->all(),
            ]);

            return null;
        }

        $hasExternalPlayer = $externalPlayerIds->isNotEmpty();
        $externalPlayerId = $hasExternalPlayer ? (string) $externalPlayerIds->first() : null;

        // Un room_user compartido identifica al vendedor, no al comprador.
        // No publicar ni registrar al vendedor como ganador económico.
        $userId = $hasExternalPlayer ? null : ($card->roomUser?->user_id ?? $card->creator_user_id);
        $user = $hasExternalPlayer ? null : ($card->roomUser?->user ?? User::find($userId));
        // El nombre real del comprador externo no se difunde en la sala.
        $userName = $hasExternalPlayer
            ? 'Comprador externo'
            : ($user?->username ?? ('Jugador #' . $userId));

        return ['userId' => $userId, 'userName' => $userName, 'externalPlayerId' => $externalPlayerId, 'hasExternalPlayer' => $hasExternalPlayer];
    }

    private function resumeExistingPrize(BingoRoom $room, BingoRound $round, BingoPattern $pattern, BingoCard $card, array $buyer, int $lastDrawId) : ?array
    {
        $cardId = (string) $card->id;
        $roundId = (string) $round->id;
        $externalPlayerId = $buyer['externalPlayerId'];

        $existing = BingoCardPrize::where('winning_card_id', $cardId)
            ->where('round_id', $roundId)
            ->lockForUpdate()
            ->first();

        if (! $existing) {
            // Cartón marcado WINNER pero sin fila de premio — estado corrupto,
            // no hay nada que pagar. Loguear para investigación manual.
            Log::error('[BingoDrawService] Cartón WINNER sin BingoCardPrize — estado inconsistente', [
                'card_id' => $cardId,
                'round_id' => $roundId,
            ]);

            return null;
        }

        // Completar titularidad y retener premios externos históricos.
        if ($externalPlayerId !== null) {
            if (! $existing->external_player_id) {
                $existing->external_player_id = $externalPlayerId;
            }
            if ($existing->hasCompletedPayment() || $existing->isClaimed()) {
                $existing->markAsDisputed();
            } elseif ($existing->isWaiting() || $existing->isProcessing()) {
                $existing->prize_status = 'suspended';
            }
            $existing->save();
        }

        // Solo reintentar premios internos no disputados.
        if ($existing->isClaimed() || $existing->isCancelled() || $existing->isDisputed()) {
            return null;
        }

        Log::warning('[BingoDrawService] Cartón ya reclamado — retomando pago del premio existente', [
            'card_prize_id' => $existing->id,
            'card_id' => $cardId,
            'round_id' => $roundId,
            'prize_status' => $existing->prize_status,
        ]);

        return $this->payloads($room, $round, $pattern, $card, $existing, $buyer, (float) $existing->usd_amount, $lastDrawId) + ['wasNewlyCreated' => false];
    }
}
