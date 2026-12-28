<?php

namespace App\Domains\Games\Bingo\Services\Game;

use App\Domains\Games\Bingo\Events\BingoGameEnded;
use App\Domains\Games\Bingo\Events\BingoGameStarted;
use App\Domains\Games\Bingo\Events\BingoNumberCalled;
use App\Domains\Games\Bingo\Events\BingoWinnerDeclared;
use App\Domains\Games\Bingo\Models\Card\BingoCard;
use App\Domains\Games\Bingo\Models\Card\BingoCardLot;
use App\Domains\Games\Bingo\Models\Card\CardPayment\BingoCardPayment;
use App\Domains\Games\Bingo\Models\Card\CardPrize\BingoCardPrize;
use App\Domains\Games\Bingo\Models\Draw\BingoDraw;
use App\Domains\Games\Bingo\Models\Draw\BingoDrawCode;
use App\Domains\Games\Bingo\Models\Pattern\BingoPattern;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Room\User\BingoRoomUser;
use App\Domains\Games\Bingo\Models\Round\BingoRound;
use App\Domains\Games\Bingo\Models\Round\BingoRoundNearWinner;
use App\Domains\Games\Bingo\Services\Room\BingoRoomAuditLogger;
use App\Domains\Games\Bingo\Services\Room\BingoRoomStatsAggregator;
use App\Domains\Games\Bingo\Services\Winner\BingoPrizePayoutService;
use App\Domains\Games\Bingo\ValueObjects\BingoVariant;
use App\Domains\Platform\WinEvent\Services\WinEventService;
use App\Exceptions\Domain\ExchangeRate\ExchangeRateException;
use App\Models\GameParticipation;
use App\Models\Games\Common\Utils\GameStatus;
use App\Models\Roles\Player\External\ExternalPlayerParticipation;
use App\Models\User;
use App\Services\ExchangeRate\CurrencyExchangeRateService;
use App\Services\Games\GameCompletionService;
use App\Services\User\UserLevelService;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class BingoDrawService
{
    /** Bolas restantes por debajo de las cuales una victoria cuenta como "lucky_winner" (sorteo casi agotado). */
    public const LUCKY_WINNER_REMAINING_THRESHOLD = 3;

    /** Número de fichas entre cada verificación de compras mid-sorteo. */
    private const ACTIVE_CARDS_REFRESH_INTERVAL = 5;
    // En local se usa config('bingo.dev_chip_interval_seconds') si no hay time_chip en la config.
    private const CHIP_INTERVAL_DEV = 3;
    private const CHIP_INTERVAL_SECONDS = 5; // fallback si time_chip no está configurado
    private const DRAW_LOCK_MIN_TTL_SECONDS = 5400;
    private const DRAW_LOCK_SAFETY_MARGIN_SECONDS = 1800;
    /** Margen extra antes de dar por muerto al worker dueño del lock (ver heartbeatIsStale). */
    private const HEARTBEAT_GRACE_SECONDS = 60;

    /** Valor que awaitHostSignal() devuelve cuando el presentador pidió deshacer la última bola. */
    private const HOST_UNDO = -1;

    /**
     * Cartones elegibles de la sala, cacheados en memoria durante la corrida del sorteo.
     * Keyed por json_encode($with) para evitar que broadcastPlayersProgress
     * (que carga ['roomUser.user']) envene el cache de detectWinnerAndEnd
     * (que necesita ['roomUser.user','cardLot']).
     *
     * Se recarga si: (a) no existe para esta sala/with, (b) es de otra sala,
     * (c) fue invalidado explícitamente, o (d) cada ACTIVE_CARDS_REFRESH_INTERVAL chips.
     *
     * @var array<string, \Illuminate\Support\Collection<int, BingoCard>>
     */
    private array $activeCardsCache = [];
    private ?string $activeCardsCacheRoomId = null;

    /**
     * Índice de la ficha actual dentro del sorteo (0-based).
     * El draw loop lo actualiza una vez por chip antes de llamar a broadcastPlayersProgress
     * y detectWinnerAndEnd, de modo que el intervalo periódico de activeCards() sea
     * "cada N chips reales", no "cada N llamadas al método".
     */
    private int $currentChipIndex = 0;

    /** Intervalo entre fichas (segundos) de la corrida activa — usado para calcular el TTL del cache de draw-state. */
    private int $currentInterval = 5;

    /** Intento de la semilla con que salió la última ficha elegida por el sistema (null = a mano). */
    private ?int $lastPickAttempt = null;

    /** Quién pidió deshacer la bola (la deja awaitHostSignal para auditar en undoLastChip). */
    private ?string $pendingUndoBy = null;

    /** Cache de tasas de cambio activas resuelta por moneda durante la corrida actual. */
    private array $rateCache = [];

    private static function heartbeatKey(string $roomId) : string
    {
        return "bingo:draw-heartbeat:{$roomId}";
    }

    private static function heartbeatMissingKey(string $roomId) : string
    {
        return "bingo:draw-heartbeat-missing:{$roomId}";
    }

    /** Parte igual de $amount entre $shares, truncada a $decimals (nunca hacia arriba). */
    private static function shareDown(float $amount, int $shares, int $decimals) : float
    {
        if ($shares <= 1) {
            return $amount;
        }

        $factor = 10 ** $decimals;

        return floor(round($amount * $factor / $shares, 6)) / $factor;
    }

    public function __construct(
        private readonly BingoPrizePayoutService $prizePayoutService,
        private readonly WinEventService $winEventService,
        private readonly BingoRoomAuditLogger $auditLogger,
        private readonly BingoRoomStatsAggregator $statsAggregator,
        private readonly CurrencyExchangeRateService $currencyExchangeRate,
        private readonly GameCompletionService $gameCompletionService,
        private readonly UserLevelService $userLevelService,
        private readonly BingoPatternPositionResolver $patternResolver = new BingoPatternPositionResolver,
    ) {
    }

    /**
     * Punto único de persistencia para un cartón ganador: bajo lock + transacción,
     * vuelve a verificar que el cartón siga ACTIVE (evita doble marcado si el sorteo
     * automático y una verificación manual del jugador caen al mismo tiempo sobre el
     * mismo cartón), lo marca como WINNER, registra el premio y emite los broadcasts.
     *
     * Devuelve null si el cartón ya no estaba ACTIVE (otro proceso lo reclamó primero).
     */
    public function claimCardWin(
        BingoRoom $room,
        BingoRound $round,
        BingoPattern $pattern,
        string $cardId,
        int $lastDrawId,
        bool $isLuckyWinner = false,
        int $shareCount = 1,
    ) : ?array {
        $roundId = (string) $round->id;
        // Cartones que completaron el patrón con la MISMA ficha: dividen el
        // premio de la ronda en partes iguales (antes cada uno cobraba el
        // premio completo y la sala pagaba N veces el bote).
        $shareCount = max(1, $shareCount);
        $cardPrize = null;

        // Pre-cargar prizes FUERA de la transacción para no hacer un SELECT adicional
        // mientras se sostiene un lockForUpdate sobre bingo_cards — reduce la ventana
        // de lock y elimina el riesgo de deadlock si otro proceso edita bingo_round_prizes
        // al mismo tiempo (los dos locks crearían un ciclo InnoDB).
        if (! $round->relationLoaded('prizes')) {
            $round->load('prizes');
        }

        $isDemoRoom = $room->isDemo();

        /** @var array{winnerData: array<string,mixed>, broadcast: array<string,mixed>}|null $txResult */
        $txResult = DB::transaction(function() use ($room, $round, $roundId, $pattern, $cardId, $lastDrawId, $isDemoRoom, $shareCount, $isLuckyWinner, &$cardPrize) {
            // Mantener el mismo orden de locks que BingoCardPaymentReviewService::reject():
            // primero pagos y después cartón. Así un rechazo concurrente no puede
            // confirmar un pago inválido mientras este proceso registra un ganador.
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
            if ($this->roomWasCancelled((string) $room->id)) {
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
            $externalPlayer = $externalPlayerId
                ? \App\Models\Roles\Player\External\ExternalPlayer::withTrashed()->find($externalPlayerId)
                : null;

            // Un room_user compartido identifica al vendedor, no al comprador.
            // No publicar ni registrar al vendedor como ganador económico.
            $userId = $hasExternalPlayer ? null : ($card->roomUser?->user_id ?? $card->creator_user_id);
            $user = $hasExternalPlayer ? null : ($card->roomUser?->user ?? User::find($userId));
            // El nombre real del comprador externo no se difunde en la sala.
            $userName = $hasExternalPlayer
                ? 'Comprador externo'
                : ($user?->username ?? ('Jugador #' . $userId));

            // Si el cartón ya es WINNER, el premio fue creado en un intento anterior
            // (el job de sorteo murió después del commit de bingo_card_prizes pero
            // antes de completar el payout). Recuperar el premio existente y
            // continuar con el pago en lugar de intentar crear un duplicado
            // (lo que lanzaría Duplicate entry sobre bingo_card_prizes_card_round_unique).
            if ((int) $card->status === BingoCard::STATUS_WINNER) {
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

                $cardPrize = $existing;
                $prize = (float) $existing->usd_amount;

                Log::warning('[BingoDrawService] Cartón ya reclamado — retomando pago del premio existente', [
                    'card_prize_id' => $cardPrize->id,
                    'card_id' => $cardId,
                    'round_id' => $roundId,
                    'prize_status' => $existing->prize_status,
                ]);

                return [
                    'winnerData' => [
                        'user_id' => $userId !== null ? (int) $userId : null,
                        'external_player_id' => $externalPlayerId,
                        'user_name' => $userName,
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
                        'winnerName' => $userName,
                        'cardId' => (int) $card->id,
                        'pattern' => $pattern->name,
                        'prize' => $prize,
                    ],
                    'wasNewlyCreated' => false,
                ];
            }

            if ((int) $card->status !== BingoCard::STATUS_ACTIVE) {
                // Otro proceso lo reclamó en un estado distinto (cancelled, etc.)
                return null;
            }

            $card->update(['status' => BingoCard::STATUS_WINNER]);
            $this->invalidateActiveCardsCache();

            $prizeAmounts = $this->resolvePrizeAmounts($room, $round, $card, $shareCount);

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
                $jackpotLocal = floor($this->convertToLocal($jackpotUsd, (string) $card->currency_id) * 100) / 100;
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
                'external_player_id' => $externalPlayerId,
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
                    \Illuminate\Support\Facades\DB::table('bingo_room_users')->where('id', (string) $card->room_user_id)
                        ->update(['prize_won_usd' => \Illuminate\Support\Facades\DB::raw('prize_won_usd + ' . number_format((float) $prizeAmounts['usd_amount'], 3, '.', ''))]);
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

            return [
                'winnerData' => [
                    'user_id' => $userId !== null ? (int) $userId : null,
                    'external_player_id' => $externalPlayerId,
                    'user_name' => $userName,
                    'card_id' => (string) $card->id,
                    'card_serial' => $card->serial_number,
                    'card_prize_id' => (string) $cardPrize->id,
                    'prize' => $prize,
                    'pattern' => $pattern->name,
                    'round' => $round->round,
                ],
                'wasNewlyCreated' => true,
                // Payload para broadcast — capturado aquí mientras los IDs están en scope.
                'broadcast' => [
                    'roomId' => (int) $room->id,
                    'drawId' => $lastDrawId,
                    'winnerId' => $userId !== null ? (int) $userId : 0,
                    'winnerName' => $userName,
                    'cardId' => (int) $card->id,
                    'pattern' => $pattern->name,
                    'prize' => $prize,
                ],
            ];
        });

        // Broadcast y pago FUERA de la transacción: la fila bingo_card_prizes ya está commitada.
        if ($txResult !== null && $cardPrize !== null) {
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
        } else {
            $winnerData = null;
        }

        return $winnerData;
    }

    /**
     * Calcula el progreso de cada jugador (fichas faltantes para el patrón activo).
     * Público para que otros servicios (ej. BingoGameService::getDrawState) puedan
     * incluirlo en la respuesta de resync sin duplicar la lógica.
     *
     * @return array<int, array{user_id: int, user_name: string, missing: int}>
     */
    public function computePlayersProgress(BingoRoom $room, array $patternPositions, array $drawnNumbers) : array
    {
        if (empty($patternPositions)) {
            return [];
        }

        $variant = $room->config?->game_variant ?? BingoVariant::BINGO_75;
        $hasFreeCell = BingoVariant::hasFreeCell($variant);
        $drawnSet = array_flip($drawnNumbers);
        $cards = $this->activeCards($room, ['roomUser.user']);
        $playerBest = [];

        foreach ($cards as $card) {
            $matrix = $card->card_numbers ?? [];
            $missing = 0;

            foreach ($patternPositions as $cell) {
                $num = $matrix[$cell['col']][$cell['row']] ?? null;
                if ($cell['free'] || ($hasFreeCell && $num === null)) {
                    continue;
                }
                if ($num === null || ! isset($drawnSet[$num])) {
                    $missing++;
                }
            }

            $userId = $card->roomUser?->user_id ?? $card->creator_user_id;
            if (! $userId) {
                continue;
            }

            $userId = (int) $userId;
            $rawName = $card->roomUser?->user?->name ?? '';
            $userName = $rawName !== '' ? $this->maskName($rawName) : ('Jugador #' . substr((string) $userId, -4));

            if (! isset($playerBest[$userId]) || $missing < $playerBest[$userId]['missing']) {
                $playerBest[$userId] = ['user_name' => $userName, 'missing' => $missing];
            }
        }

        if (empty($playerBest)) {
            return [];
        }

        $players = [];
        foreach ($playerBest as $userId => $info) {
            $players[] = ['user_id' => $userId, 'user_name' => $info['user_name'], 'missing' => $info['missing']];
        }
        // Empates en bolas faltantes deben conservar un orden estable entre emisiones.
        usort($players, fn ($a, $b) => ($a['missing'] <=> $b['missing']) ?: ($a['user_id'] <=> $b['user_id']));

        return $players;
    }

    public function startDraw(BingoRoom $room) : array
    {
        @set_time_limit(0);
        ignore_user_abort(true);

        $roomId = (string) $room->id;

        if (! $room->relationLoaded('config')) {
            $room->load('config');
        }

        // ShouldBeUniqueUntilProcessing libera el lock de cola al comenzar el job.
        // El lock distribuido debe cubrir la duración real del sorteo: 90 bolas
        // a 60 s ya superan los 90 min fijos anteriores, permitiendo que otro
        // worker entre mientras el primer sorteo sigue activo.
        $variant = $room->config?->game_variant ?? BingoVariant::BINGO_75;
        $expectedDrawSeconds = BingoVariant::totalChips($variant) * $this->resolveChipInterval($room);
        if ($this->isHostPaced($room)) {
            // En vivo: el ritmo lo marca el presentador; margen amplio (el latido
            // se renueva mientras espera, así que un worker muerto se sigue detectando).
            $expectedDrawSeconds = max($expectedDrawSeconds, 6 * 3600);
        }
        $lockTtl = max(
            self::DRAW_LOCK_MIN_TTL_SECONDS,
            $expectedDrawSeconds + self::DRAW_LOCK_SAFETY_MARGIN_SECONDS,
        );
        $drawLock = Cache::lock("bingo:draw-lock:{$roomId}", $lockTtl);

        if (! $drawLock->get()) {
            // El lock dura todo el sorteo (mínimo 90 min). Si el worker que lo
            // tenía murió (deploy, OOM), sin esto la sala quedaba congelada
            // hasta que venciera. El latido lo renueva cada ficha: si está
            // vencido, el dueño anterior ya no sortea y se puede retomar.
            if (! $this->heartbeatIsStale($roomId, $this->resolveChipInterval($room))) {
                Log::warning('[BingoDrawService] Otro worker ya tiene el lock del sorteo — abortando duplicado', [
                    'room_id' => $roomId,
                ]);

                return ['success' => false, 'room_id' => $roomId, 'reason' => 'lock_held'];
            }

            Log::warning('[BingoDrawService] Lock del sorteo sin latido — el worker anterior murió, se retoma', [
                'room_id' => $roomId,
                'last_heartbeat' => Cache::get(self::heartbeatKey($roomId)),
            ]);
            $drawLock->forceRelease();

            if (! $drawLock->get()) {
                return ['success' => false, 'room_id' => $roomId, 'reason' => 'lock_held'];
            }
        }

        try {
            $this->beatHeartbeat($roomId);

            return $this->runDraw($room);
        } finally {
            Cache::forget(self::heartbeatKey($roomId));
            Cache::forget(self::heartbeatMissingKey($roomId));
            $drawLock->release();
        }
    }

    private function activeCards(BingoRoom $room, array $with) : \Illuminate\Support\Collection
    {
        $roomId = (string) $room->id;
        $withKey = json_encode($with);

        $baseStale = $this->activeCardsCacheRoomId !== $roomId
            || ! isset($this->activeCardsCache[$withKey]);

        $chipIndex = $this->currentChipIndex;
        // Los pagos pueden pasar de PENDING a APPROVED/REJECTED sin cambiar
        // el número total de cartones. Por eso la recarga es temporal, no depende
        // de comparar únicamente el count de ACTIVE.
        $periodicStale = ! $baseStale
            && $chipIndex > 0
            && ($chipIndex % self::ACTIVE_CARDS_REFRESH_INTERVAL === 0);

        if ($baseStale || $periodicStale) {
            $loaded = BingoCard::where('room_id', $roomId)
                ->where('status', BingoCard::STATUS_ACTIVE)
                ->eligibleForDraw()
                ->with($with)
                ->get();

            if ($baseStale) {
                // Primer load o sala distinta — reiniciar todo el cache.
                $this->activeCardsCache = [$withKey => $loaded];
                $this->activeCardsCacheRoomId = $roomId;
            } else {
                // Recarga periódica — recargar TODAS las variantes
                // en cache para evitar que una evicción cause un query extra en el mismo chip
                // (broadcastPlayersProgress y detectWinnerAndEnd usan distintos $with).
                foreach (array_keys($this->activeCardsCache) as $k) {
                    if ($k === $withKey) {
                        $this->activeCardsCache[$k] = $loaded;
                    } else {
                        // Clonar antes de load(): Collection::load() muta en-place y
                        // retorna $this, por lo que sin clone ambas keys quedarían como
                        // el mismo objeto PHP y las relaciones se pisarían mutuamente.
                        $otherWith = json_decode($k, true);
                        $this->activeCardsCache[$k] = (clone $loaded)->load($otherWith);
                    }
                }
            }
        }

        return $this->activeCardsCache[$withKey];
    }

    /** Ver closeRoomIfFinalRound(): corre tras confirmar el cierre de la sala. */
    private function afterRoomFinished(BingoRoom $room) : void
    {
        // Pagar al creador su comisión (+ fondos del premio en Premio/Servicio
        // puras) de las ventas con billetera. Nunca lanza: un fallo queda como
        // alerta de conciliación. Idempotente si el cierre se reintenta.
        try {
            app(\App\Domains\Games\Bingo\Services\Room\Metrics\BingoRoomCreatorPayoutService::class)->payoutOnClose($room);
        } catch (Throwable $e) {
            Log::error('[BingoDrawService] Error al pagar al creador de la sala', [
                'room_id' => $room->id,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            $room->refresh();
            $this->statsAggregator->aggregate($room);
        } catch (Throwable $e) {
            Log::warning('[BingoDrawService] Error al calcular estadísticas de sala', [
                'room_id' => $room->id,
                'error' => $e->getMessage(),
            ]);
        }

        $this->reportGamesPlayed($room);
    }

    /**
     * Ronda cerrada sin ganador (p. ej. ningún cartón elegible porque todos los
     * pagos seguían en revisión) con bote en dinero: queda como alerta de
     * conciliación para decidir su destino, en vez de quedar el bote olvidado.
     */
    private function alertRoundWithoutWinner(BingoRoom $room, BingoRound $round) : void
    {
        $pool = (float) ($room->fresh()?->prize_pool ?? 0);
        if ($pool <= 0) {
            return;
        }

        app(\App\Services\Platform\FinancialReconciliationService::class)->record(
            type: \App\Models\Platform\FinancialReconciliationItem::TYPE_BINGO_ROUND_NO_WINNER,
            message: "La ronda {$round->round} de la sala #{$room->uuid_code} terminó sin ganador con bote de {$pool} USD: decidir su destino.",
            amount: $pool,
            roomId: (string) $room->id,
            idempotencyKey: "bingo-round-no-winner-{$round->id}",
            details: ['round_id' => (string) $round->id, 'currency' => 'USD'],
        );
    }

    /**
     * Sala en vivo: espera la señal "siguiente bola" del presentador en vez de
     * dormir time_chip segundos. Devuelve la bola que el presentador sorteó a
     * mano (null = la elige el sistema). Respeta la pausa, descarta pulsaciones durante
     * el mínimo entre bolas (doble clic) y, si el presentador desaparece
     * (host_idle_auto_seconds), retoma el ritmo automático para no colgar el
     * worker. Renueva el latido mientras espera y sale si la sala se cancela.
     */
    private function awaitHostSignal(BingoRoom $room, bool $first = false) : ?int
    {
        $roomId = (string) $room->id;
        $gap = (int) config('bingo.host_min_gap_seconds', 2);

        // El presentador ya no respondía: la sala sigue en automático hasta que
        // vuelva a pedir una bola (requestNext limpia esta marca).
        if (Cache::has(BingoPresenterService::autoKey($roomId))) {
            if (! Cache::has(BingoPresenterService::nextKey($roomId))) {
                $auto = $this->resolveChipInterval($room);
                if ($auto > 0) {
                    sleep($auto);
                }

                return null;
            }
            Cache::forget(BingoPresenterService::autoKey($roomId));
        }

        if (! $first && $gap > 0) {
            sleep($gap);
        }
        // Pulsaciones durante la bola anterior / el mínimo: no cuentan. La
        // señal previa a la primera bola sí vale (el presentador puede adelantarse).
        if (! $first) {
            Cache::forget(BingoPresenterService::nextKey($roomId));
        }

        $idleLimit = (int) config('bingo.host_idle_auto_seconds', 0);
        $deadline = $idleLimit > 0 ? microtime(true) + $idleLimit : null;

        while (true) {
            $this->beatHeartbeat($roomId);

            if ($this->roomWasCancelled($roomId)) {
                return null;
            }

            // Deshacer la última bola vale incluso en pausa. Antes de la primera bola no hay nada que deshacer.
            if (is_array($undo = Cache::pull(BingoPresenterService::undoKey($roomId)))) {
                if (! $first) {
                    $this->pendingUndoBy = isset($undo['by']) ? (string) $undo['by'] : null;

                    return self::HOST_UNDO;
                }
            }

            if (Cache::has(BingoPresenterService::pausedKey($roomId))) {
                // En pausa no corre el reloj de inactividad.
                $deadline = $idleLimit > 0 ? microtime(true) + $idleLimit : null;
            } elseif (is_array($signal = Cache::pull(BingoPresenterService::nextKey($roomId)))) {
                // ['chip' => n] = bola sorteada a mano por el presentador; ['chip' => null] = la elige el sistema.
                return isset($signal['chip']) ? (int) $signal['chip'] : null;
            } elseif ($deadline !== null && microtime(true) >= $deadline) {
                Cache::put(BingoPresenterService::autoKey($roomId), 1, now()->addDay());
                Log::warning('[BingoDrawService] El presentador no respondió — se retoma el ritmo automático', ['room_id' => $roomId]);

                try {
                    broadcast(new \App\Domains\Games\Bingo\Events\BingoPresenterUpdated((int) $roomId, 'auto', null));
                } catch (Throwable $e) {
                    report($e);
                }

                return null;
            }

            usleep(300_000);
        }
    }

    /** Marca de "sigo sorteando" del worker que tiene el lock (se renueva cada ficha). */
    private function beatHeartbeat(string $roomId) : void
    {
        Cache::put(self::heartbeatKey($roomId), now()->timestamp, now()->addDay());
    }

    private function broadcastPlayersProgress(BingoRoom $room, array $patternPositions, array $drawnNumbers) : void
    {
        $players = $this->computePlayersProgress($room, $patternPositions, $drawnNumbers);
        if (! empty($players)) {
            broadcast(new \App\Domains\Games\Bingo\Events\BingoPlayersProgress((int) $room->id, $players));
        }
    }

    /**
     * Emite un evento del sorteo reintentando si el servidor de tiempo real
     * falla (config('broadcasting.bingo_retry_delays')). Con un corte breve de
     * Reverb la ficha llega con unos segundos de demora en vez de cortar el
     * job; si sigue caído tras todos los intentos, relanza la excepción y el
     * job se reintenta desde la última ficha persistida. Mientras espera,
     * renueva el latido para que no se tome al worker por muerto.
     */
    private function broadcastReliably(object $event) : void
    {
        $delays = array_values((array) config('broadcasting.bingo_retry_delays', [1, 2, 4, 8, 15]));

        for ($attempt = 0;; $attempt++) {
            try {
                broadcast($event);

                return;
            } catch (Throwable $e) {
                if ($attempt >= count($delays)) {
                    throw $e;
                }

                Log::warning('[BingoDrawService] Falló la emisión en tiempo real — reintentando', [
                    'event' => $event::class,
                    'attempt' => $attempt + 1,
                    'error' => $e->getMessage(),
                ]);

                if (property_exists($event, 'roomId')) {
                    $this->beatHeartbeat((string) $event->roomId);
                }
                if ((int) $delays[$attempt] > 0) {
                    sleep((int) $delays[$attempt]);
                }
            }
        }
    }

    /**
     * Si la ronda que acaba de terminar es la última configurada para la sala,
     * cambia el status de la sala a FINISHED y registra finished_at.
     */
    private function closeRoomIfFinalRound(BingoRoom $room, BingoRound $round) : void
    {
        // Obtener número total de rondas desde la configuración de la sala
        $config = $room->relationLoaded('config') ? $room->config : $room->load('config')->config;
        $totalRounds = (int) ($config?->rounds ?? 1);

        // Contar cuántas rondas están ya FINISHED (incluyendo la que acaba de cerrarse)
        $finishedRounds = BingoRound::where('room_id', (string) $room->id)
            ->where('status', 'FINISHED')
            ->count();

        Log::info('[BingoDrawService] Evaluando cierre de sala', [
            'room_id' => $room->id,
            'round_finished' => $round->round,
            'total_rounds' => $totalRounds,
            'finished_count' => $finishedRounds,
        ]);

        if ($finishedRounds < $totalRounds) {
            // Quedan rondas pendientes — no cerrar la sala todavía.
            $this->scheduleNextRound($room);

            return;
        }

        // Es la ronda final: cambiar status de la sala a FINISHED
        $finishedId = GameStatus::codeToId('FINISHED');

        if (! $finishedId) {
            Log::warning('[BingoDrawService] No existe GameStatus con code=FINISHED — sala no cerrada automáticamente');

            return;
        }

        $room->update([
            'status_id' => $finishedId,
            'finished_at' => now(),
        ]);

        Log::info('[BingoDrawService] Sala cerrada (FINISHED)', [
            'room_id' => $room->id,
            'status_id' => $finishedId,
            'finished_at' => now()->toISOString(),
        ]);

        // Efectos externos al cierre (pago al creador, estadísticas, partidas
        // jugadas) DESPUÉS de confirmar la transacción de closeRoundAndRoom():
        // dentro de ella alargaban los locks de ronda/sala, y si la transacción
        // se revertía igual quedaban hechos.
        DB::afterCommit(fn () => $this->afterRoomFinished($room));
    }

    /**
     * Marca la ronda como FINISHED y registra la última ficha.
     */
    private function closeRound(BingoRound $round) : void
    {
        $round->update([
            'status' => 'FINISHED',
            // Filtrar también por round_id para no coger el último chip de otra ronda
            // en juegos multi-ronda con timestamps de segundo granularity.
            'last_chip' => BingoDraw::where('room_id', (string) $round->room_id)
                ->where('round_id', (string) $round->id)
                ->orderBy('created_at', 'desc')
                ->value('chip'),
        ]);

        BingoGameService::forgetRoundCache((string) $round->room_id);

        Log::info('[BingoDrawService] Ronda cerrada', [
            'round_id' => $round->id,
            'round' => $round->round,
        ]);
    }

    /**
     * Cierra la ronda y luego la sala (si es la ronda final) dentro de una
     * transacción para evitar el estado inconsistente "ronda FINISHED + sala IN_PROGRESS".
     * Si closeRoomIfFinalRound() falla, lanza excepción y la transacción revierte
     * el cierre de ronda también — el reintento del job lo reintenta completo.
     */
    private function closeRoundAndRoom(BingoRound $round, BingoRoom $room) : void
    {
        DB::transaction(function() use ($round, $room) {
            $this->closeRound($round);
            $this->closeRoomIfFinalRound($room, $round);
        });

        // Ya confirmado: que el resync (draw-state) vea la ronda nueva y no la que acaba de cerrar.
        BingoGameService::forgetRoundCache((string) $room->id);
    }

    /**
     * Convierte un monto USD a moneda local con la tasa activa de la moneda del
     * cartón. Sin tasa activa lanza (requireActiveRate): nunca se paga el monto
     * en USD como si fuera moneda local.
     */
    private function convertToLocal(float $usdAmount, string $currencyId) : float
    {
        return round($usdAmount * $this->requireActiveRate($currencyId), 4);
    }

    private function createDrawRecord(string $roomId, string $roundId, int $chip, int $time, string $variant, array $allDrawnSoFar) : BingoDraw
    {
        $attempt = $this->lastPickAttempt;
        $this->lastPickAttempt = null;

        $draw = BingoDraw::create([
            'pick_attempt' => $attempt,
            'room_id' => $roomId,
            'round_id' => $roundId,
            'chip' => (string) $chip,
            'code' => BingoVariant::chipCode($variant, $chip),
            'time' => $time,
            'status' => 'FINISHED',
        ]);

        // Cache-aside write: usar el array en memoria en lugar de re-leer la DB.
        // Evita la tormenta de lecturas cuando múltiples clientes hacen resync
        // simultáneamente. La clave es la misma que usa BingoGameService::getDrawState().
        Cache::put(
            "bingo:draw-state:draw:{$roomId}:{$roundId}",
            $allDrawnSoFar,
            max($this->currentInterval + 2, 6),
        );

        return $draw;
    }

    private function detectWinnerAndEnd(
        BingoRoom $room,
        BingoRound $round,
        BingoPattern $pattern,
        array $patternPositions,
        array $drawnNumbers,
        int $lastDrawId,
    ) : ?array {
        // Salida rápida: si el patrón no tiene posiciones definidas no hay bingo posible
        if (empty($patternPositions)) {
            return null;
        }

        // Reclamo manual ("¡BINGO!" vía check-bingo, incluido el de jugadores externos)
        // que ganó la carrera: si ya existe un premio para la ronda activa, el ganador
        // ya fue declarado (y posiblemente pagado) por otro proceso. Sin este chequeo
        // claimCardWin() devolvía null para ese cartón (premio ya pagado) y el sorteo
        // seguía cantando fichas — e incluso podía premiar a un segundo cartón en una
        // ficha posterior. Se verifica ANTES de recorrer los cartones para no crear
        // premios adicionales en la ronda.
        $existingPrizes = BingoCardPrize::where('round_id', (string) $round->id)->get();
        if ($existingPrizes->isNotEmpty()) {
            return $this->endWithExistingPrizes($room, $round, $pattern, $existingPrizes, $drawnNumbers, $lastDrawId);
        }

        $drawnSet = array_flip($drawnNumbers);

        $cards = $this->activeCards($room, ['roomUser.user', 'cardLot']);

        // Victoria "de suerte": quedaban pocas bolas por cantar en todo el pool
        // de la variante cuando se completó el patrón (no simplemente "el número
        // recién cantado", porque por diseño del sorteo eso siempre es cierto
        // para cualquier ganador).
        $variant = $room->config?->game_variant ?? BingoVariant::BINGO_75;
        $totalChips = BingoVariant::totalChips($variant);
        $remainingChips = $totalChips - count($drawnNumbers);
        $isLuckyWinner = $remainingChips <= self::LUCKY_WINNER_REMAINING_THRESHOLD;
        $hasFreeCell = BingoVariant::hasFreeCell($variant);

        $winningCardIds = [];
        $nearCards = [];

        foreach ($cards as $card) {
            $matrix = $card->card_numbers ?? [];

            $missing = 0;
            foreach ($patternPositions as $cell) {
                $num = $matrix[$cell['col']][$cell['row']] ?? null;

                // Celda libre del cartón: siempre cuenta como completada. $cell['free']
                // es la posición estática de la variante; cuando la sala permite mover
                // la libre, el null real puede estar en otra celda (ver hasFreeCell).
                if ($cell['free'] || ($hasFreeCell && $num === null)) {
                    continue;
                }

                if ($num === null || ! isset($drawnSet[$num])) {
                    // Con 2+ faltantes el cartón ni gana ni es cuasi-ganador: no hace falta seguir.
                    if (++$missing > 1) {
                        break;
                    }
                }
            }

            if ($missing === 1) {
                $nearCards[] = $card;

                continue;
            }

            if ($missing > 1) {
                continue;
            }

            $winningCardIds[] = (string) $card->id;
        }

        // Primero todos los ganadores de esta ficha, después el reparto: cada
        // claimCardWin() paga en el acto, así que el divisor tiene que estar
        // decidido antes del primer pago.
        $winners = [];
        foreach ($winningCardIds as $cardId) {
            $winnerData = $this->claimCardWin($room, $round, $pattern, $cardId, $lastDrawId, $isLuckyWinner, count($winningCardIds));
            if ($winnerData !== null) {
                $winners[] = $winnerData;
            }
        }

        if (empty($winners)) {
            return null;
        }

        $this->recordNearWinners($round, $nearCards, $winningCardIds, count($drawnNumbers));

        // Cerrar la ronda y la sala (si es la ronda final) en una sola transacción
        $this->closeRoundAndRoom($round, $room);

        // Evento de fin de juego para toda la sala. 'prize' es el total repartido
        // en este chip — si dos o más cartones completan el patrón a la vez (cada
        // uno con su propio winners[]['prize']), sumarlos aquí evita que este
        // campo resumen quede trunco al monto de un solo ganador; el desglose
        // por ganador sigue disponible en winners[].
        $totalPrize = array_sum(array_column($winners, 'prize'));

        try {
            broadcast(new BingoGameEnded(
                roomId: (int) $room->id,
                drawId: $lastDrawId,
                hasWinner: true,
                totalDrawn: count($drawnNumbers),
                winners: $winners,
                prize: $totalPrize,
                endTime: now()->toISOString(),
            ));
        } catch (Throwable $e) {
            Log::error('[BingoDrawService] Error al emitir BingoGameEnded (con ganador) — sorteo ya cerrado en BD', [
                'room_id' => $room->id,
                'error' => $e->getMessage(),
            ]);
        }

        $this->auditLogger->log($room, BingoRoomAuditLogger::EVENT_WINNER_DECLARED, 'system', 'Ganador(es) declarado(s)', [
            'round_id' => (string) $round->id,
            'total_drawn' => count($drawnNumbers),
            'winner_count' => count($winners),
            'prize' => $totalPrize,
            'prize_ids' => array_column($winners, 'card_prize_id'),
        ]);
        $this->auditLogger->log($room, BingoRoomAuditLogger::EVENT_DRAW_FINISHED, 'system', 'Sorteo finalizado con ganador', ['total_drawn' => count($drawnNumbers)]);

        Log::info('[BingoDrawService] Ganador(es) — sorteo detenido', [
            'room_id' => $room->id,
            'round_id' => (string) $round->id,
            'round' => $round->round,
            'pattern' => $pattern->name,
            'drawn' => count($drawnNumbers),
            'winners' => count($winners),
        ]);

        return [
            'success' => true,
            'room_id' => $room->id,
            'total_chips' => count($drawnNumbers),
            'winners' => $winners,
        ];
    }

    /**
     * Elige la próxima ficha al momento de cantarla, uniformemente entre las
     * que faltan, con random_int() (CSPRNG — shuffle()/mt_rand usan Mersenne
     * Twister, reconstruible a partir de salidas observadas). Antes se
     * pre-generaba y persistía la secuencia completa al iniciar, lo que
     * permitía a cualquiera con lectura de la BD conocer las fichas futuras.
     *
     * @param int[] $drawn
     */
    private function drawNextChip(int $totalChips, array $drawn, ?string $roundId = null) : int
    {
        // Sorteo verificable: derivada de una semilla comprometida al iniciar la ronda (BingoDrawFairness).
        $this->lastPickAttempt = null;
        if ($roundId !== null) {
            try {
                if ($picked = app(BingoDrawFairness::class)->pick($roundId, $totalChips, $drawn)) {
                    $this->lastPickAttempt = $picked['attempt'];

                    return $picked['chip'];
                }
            } catch (Throwable $e) {
                Log::warning('[BingoDrawService] Sorteo verificable no disponible; se usa random_int', ['round_id' => $roundId, 'error' => $e->getMessage()]);
            }
        }

        $remaining = array_values(array_diff(range(1, $totalChips), $drawn));

        return $remaining[random_int(0, count($remaining) - 1)];
    }

    /**
     * Cierra ronda/sala cuando el ganador ya fue declarado por otro proceso
     * (reclamo manual vía check-bingo). No crea ni re-paga premios: solo cierra
     * y emite el fin de juego con los premios ya registrados en la ronda.
     *
     * @param \Illuminate\Support\Collection<int, BingoCardPrize> $prizes
     */
    private function endWithExistingPrizes(
        BingoRoom $room,
        BingoRound $round,
        BingoPattern $pattern,
        \Illuminate\Support\Collection $prizes,
        array $drawnNumbers,
        int $lastDrawId,
    ) : array {
        $this->closeRoundAndRoom($round, $room);

        $winners = $prizes->map(fn (BingoCardPrize $prize) => [
            'user_id' => (int) $prize->creator_user_id,
            'card_id' => (string) $prize->winning_card_id,
            'card_prize_id' => (string) $prize->id,
            'prize' => (float) $prize->usd_amount,
            'pattern' => $prize->winning_pattern ?? $pattern->name,
            'round' => $round->round,
        ])->values()->all();

        $totalPrize = array_sum(array_column($winners, 'prize'));

        try {
            broadcast(new BingoGameEnded(
                roomId: (int) $room->id,
                drawId: $lastDrawId,
                hasWinner: true,
                totalDrawn: count($drawnNumbers),
                winners: $winners,
                prize: $totalPrize,
                endTime: now()->toISOString(),
            ));
        } catch (Throwable $e) {
            Log::error('[BingoDrawService] Error al emitir BingoGameEnded (ganador previo) — sorteo ya cerrado en BD', [
                'room_id' => $room->id,
                'error' => $e->getMessage(),
            ]);
        }

        $this->auditLogger->log($room, BingoRoomAuditLogger::EVENT_DRAW_FINISHED, 'system', 'Sorteo finalizado: ganador ya declarado por reclamo manual', [
            'round_id' => (string) $round->id,
            'total_drawn' => count($drawnNumbers),
            'prize_ids' => array_column($winners, 'card_prize_id'),
        ]);

        Log::info('[BingoDrawService] Ganador ya declarado por otro proceso — sorteo detenido', [
            'room_id' => $room->id,
            'round_id' => (string) $round->id,
            'drawn' => count($drawnNumbers),
            'prizes' => count($winners),
        ]);

        return [
            'success' => true,
            'room_id' => $room->id,
            'total_chips' => count($drawnNumbers),
            'winners' => $winners,
            'alreadyFinished' => true,
        ];
    }

    /**
     * Obtiene la tasa de cambio activa más reciente para una moneda, delegando
     * a la fuente única de verdad (CurrencyExchangeRateService → exchange_rates).
     * Cacheada en memoria por moneda durante la corrida actual del servicio:
     * un sorteo puede tener decenas de cartones ganadores y todos comparten
     * la misma tasa vigente en ese instante.
     *
     * Devuelve null (en vez de lanzar) si no hay tasa activa: un sorteo ya en
     * curso no debe interrumpirse a mitad de camino por esto — el llamador
     * decide cómo proceder (ver convertToLocal) y siempre queda registrado.
     */
    private function getActiveRateOrNull(string $currencyId) : ?float
    {
        if (array_key_exists($currencyId, $this->rateCache)) {
            return $this->rateCache[$currencyId];
        }

        try {
            return $this->rateCache[$currencyId] = $this->currencyExchangeRate->getActiveRate($currencyId);
        } catch (ExchangeRateException $e) {
            Log::error('[BingoDrawService] Sin tasa de cambio activa al calcular premio — monto quedará SIN CONVERTIR (revisar manualmente)', [
                'currency_id' => $currencyId,
                'error' => $e->getMessage(),
            ]);

            return $this->rateCache[$currencyId] = null;
        }
    }

    /**
     * Sin latido reciente: el worker dueño del lock dejó de sortear. Margen de
     * tres intervalos más 60 s, para no robar el lock a un sorteo vivo que tarde
     * en emitir una ficha.
     *
     * Si el latido no existe pero el lock sigue tomado, no se puede asumir que el dueño vive: la
     * clave se pierde si Redis la desaloja por memoria o se reinicia sin persistencia, y entonces el
     * sorteo quedaba congelado hasta que venciera el lock (mínimo 90 min). Se anota cuándo se vio
     * por primera vez la ausencia y solo se declara vencido si persiste más que ese mismo margen
     * (un dueño vivo la reescribe en cada ficha; así tampoco se roba el lock en el instante entre
     * tomarlo y el primer latido, ni a un lock de una versión anterior que aún no latía).
     */
    private function heartbeatIsStale(string $roomId, int $interval) : bool
    {
        $margin = max($interval, 1) * 3 + self::HEARTBEAT_GRACE_SECONDS;
        $last = Cache::get(self::heartbeatKey($roomId));

        if ($last === null) {
            $missingKey = self::heartbeatMissingKey($roomId);
            $since = Cache::get($missingKey);

            if ($since === null) {
                Cache::put($missingKey, now()->timestamp, now()->addDay());

                return false;
            }

            return now()->timestamp - (int) $since > $margin;
        }

        Cache::forget(self::heartbeatMissingKey($roomId));

        return now()->timestamp - (int) $last > $margin;
    }

    /** Invalida el cache de cartones activos — usar tras cambiar el status de un cartón. */
    private function invalidateActiveCardsCache() : void
    {
        $this->activeCardsCache = [];
        // No resetear currentChipIndex — lo actualiza el draw loop por chip.
    }

    private function isHostPaced(BingoRoom $room) : bool
    {
        return ($room->config?->draw_pacing ?? BingoPresenterService::PACING_AUTO) === BingoPresenterService::PACING_HOST;
    }

    /**
     * Resuelve el monto del premio (USD y moneda local) para un cartón ganador.
     *
     * Si la ronda es de tipo FIXED y existe un valor configurado por moneda
     * (`bingo_round_prizes`) para la moneda del cartón, se usa ese valor
     * (en moneda local), derivando el equivalente en USD mediante la tasa activa.
     * En cualquier otro caso, se usa el bote de la sala (`prize_pool`, en USD).
     */
    private function maskName(string $name) : string
    {
        $parts = preg_split('/\s+/', trim($name));
        $first = $parts[0] ?? '';
        $visible = mb_substr($first, 0, 4);

        return $visible . str_repeat('*', max(0, mb_strlen($first) - 4))
            . (isset($parts[1]) ? ' ' . mb_substr($parts[1], 0, 1) . '.' : '');
    }

    /**
     * Guarda quién estuvo a 1 ficha de ganar (excluye a quien ganó la ronda).
     * Es solo métrica: nunca debe afectar el cierre de la ronda.
     *
     * @param iterable<BingoCard> $nearCards
     * @param string[]            $winningCardIds
     */
    private function recordNearWinners(BingoRound $round, iterable $nearCards, array $winningCardIds, int $ballsDrawn) : void
    {
        try {
            $winnerUsers = BingoCard::whereIn('id', $winningCardIds)
                ->with('roomUser')
                ->get()
                ->map(fn ($c) => (string) ($c->roomUser?->user_id ?? $c->creator_user_id))
                ->all();

            $perUser = [];
            foreach ($nearCards as $card) {
                $userId = (string) ($card->roomUser?->user_id ?? $card->creator_user_id);
                if ($userId === '' || in_array($userId, $winnerUsers, true)) {
                    continue;
                }
                $perUser[$userId] = ($perUser[$userId] ?? 0) + 1;
            }

            foreach ($perUser as $userId => $count) {
                BingoRoundNearWinner::updateOrCreate(
                    ['round_id' => (string) $round->id, 'user_id' => $userId],
                    [
                        'room_id' => (string) $round->room_id,
                        'cards_count' => $count,
                        'balls_drawn' => $ballsDrawn,
                        'winners_count' => count($winningCardIds),
                    ],
                );
            }
        } catch (Throwable $e) {
            Log::warning('[BingoDrawService] No se pudieron registrar los cuasi-ganadores', [
                'round_id' => (string) $round->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Registra "partida jugada" (XP/logros) para cada jugador de la sala que ya
     * cerró. Los ganadores ya recibieron su XP de victoria en claimCardWin(); aquí
     * solo se les evita duplicar la entrada de "partida jugada" via reportParticipation,
     * que ya la registra junto con el XP de victoria. Vendedores/administradores de
     * la sala (role SELLER/ADMIN) no cuentan como jugadores para este propósito.
     */
    private function reportGamesPlayed(BingoRoom $room) : void
    {
        try {
            $players = BingoRoomUser::where('room_id', (string) $room->id)->get()
                ->filter(fn (BingoRoomUser $ru) => $ru->isPlayer());

            $xpForPlaying = $this->userLevelService->calculateXpReward('game_played');

            foreach ($players as $roomUser) {
                if ($roomUser->winner === 'Y') {
                    // Ya se registró en claimCardWin() con won=true.
                    continue;
                }

                $user = $roomUser->user;
                if (! $user) {
                    continue;
                }

                $this->gameCompletionService->reportParticipation(
                    user: $user,
                    game: GameParticipation::GAME_BINGO,
                    won: false,
                    xp: $xpForPlaying,
                    roomId: (string) $room->id,
                );
            }
        } catch (Throwable $e) {
            Log::warning('[BingoDrawService] Error al registrar partidas jugadas de la sala', [
                'room_id' => $room->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * No permitir fallback 1:1 entre monedas distintas.
     *
     * @throws ExchangeRateException
     */
    private function requireActiveRate(string $currencyId) : float
    {
        $rate = $this->getActiveRateOrNull($currencyId);

        if ($rate === null || $rate <= 0) {
            throw ExchangeRateException::noActiveRate($currencyId);
        }

        return $rate;
    }

    /**
     * Intervalo efectivo entre bolas, compartido por el TTL del lock y el loop.
     */
    private function resolveChipInterval(BingoRoom $room) : int
    {
        $configInterval = (int) ($room->config?->time_chip ?? 0);

        return $configInterval > 0
            ? $configInterval
            : (app()->environment('local')
                ? (int) config('bingo.dev_chip_interval_seconds', self::CHIP_INTERVAL_DEV)
                : self::CHIP_INTERVAL_SECONDS);
    }

    /**
     * Bola sorteada a mano por el presentador: solo vale si está en rango y no
     * salió ya (defensa en profundidad: BingoPresenterService ya lo valida al
     * recibirla). Si no vale, se cae a la elección del sistema y se deja log.
     *
     * @param int[] $drawn
     */
    private function resolveHostChip(?int $chip, int $totalChips, array $drawn, string $roomId) : ?int
    {
        if ($chip === null) {
            return null;
        }

        if ($chip < 1 || $chip > $totalChips || in_array($chip, $drawn, true)) {
            Log::error('[BingoDrawService] Bola manual del presentador inválida — la elige el sistema', [
                'room_id' => $roomId,
                'chip' => $chip,
            ]);

            return null;
        }

        return $chip;
    }

    /**
     * Monto del premio de UN cartón ganador. Con $shareCount > 1 (varios
     * cartones completaron el patrón con la misma ficha) cada uno recibe una
     * parte igual, redondeada hacia abajo para que la suma nunca supere el
     * premio de la ronda.
     */
    private function resolvePrizeAmounts(BingoRoom $room, BingoRound $round, BingoCard $card, int $shareCount = 1) : array
    {
        $shareCount = max(1, $shareCount);

        if ($round->prize_type === 'FIXED') {
            // prizes pre-cargados por claimCardWin() antes de abrir la TX
            $fixedPrize = $round->prizes->firstWhere('currency_id', (string) $card->currency_id);

            if ($fixedPrize) {
                $localAmount = self::shareDown((float) $fixedPrize->prize_value, $shareCount, 2);
                $rate = $this->requireActiveRate((string) $card->currency_id);
                $usdAmount = round($localAmount / $rate, 4);

                return ['usd_amount' => $usdAmount, 'local_amount' => $localAmount];
            }

            // Sin precio configurado para la moneda del cartón — sin pago monetario
            Log::warning('[BingoDrawService] Ronda FIXED sin precio para la moneda del cartón ganador', [
                'round_id' => $round->id,
                'room_id' => $room->id,
                'currency_id' => $card->currency_id,
            ]);

            return ['usd_amount' => 0.0, 'local_amount' => 0.0];
        }

        // Rondas de tipo OTHER son premios físicos — sin monto monetario
        if ($round->prize_type === 'OTHER') {
            return ['usd_amount' => 0.0, 'local_amount' => 0.0];
        }

        $totalUsd = (float) ($room->prize_pool ?? 0);

        // Para rondas PCT, el porcentaje está en bingo_round_prizes.prize_value (sin currency_id)
        if ($round->prize_type === 'PCT') {
            // prizes pre-cargados por claimCardWin() antes de abrir la TX
            $pctEntry = $round->prizes->firstWhere('currency_id', null);
            if ($pctEntry) {
                $pct = (float) $pctEntry->prize_value;
            } else {
                // Fallback 1: rounds_pct del config ÷ número de rondas
                // Fallback 2: división igualitaria del 100%
                $totalRounds = max(1, (int) ($room->config?->rounds ?? 1));
                $pct = $room->config?->rounds_pct !== null
                    ? (float) $room->config->rounds_pct / $totalRounds
                    : (100.0 / $totalRounds);

                Log::warning('[BingoDrawService] Ronda PCT sin entrada en bingo_round_prizes — usando fallback', [
                    'round_id' => $round->id,
                    'room_id' => $room->id,
                    'fallback_pct' => $pct,
                ]);
            }
            $usdAmount = round($totalUsd * ($pct / 100.0), 4);
        } else {
            $totalRounds = max(1, (int) ($room->config?->rounds ?? 1));
            $usdAmount = round($totalUsd / $totalRounds, 4);
        }

        // usd_amount es decimal(12,2): truncar a 2 decimales (MySQL redondearía, a veces hacia arriba).
        $usdAmount = self::shareDown($usdAmount, $shareCount, 2);
        $localAmount = $this->convertToLocal($usdAmount, (string) $card->currency_id);

        return [
            'usd_amount' => $usdAmount,
            // La billetera acredita con 2 decimales: redondear hacia abajo evita
            // que el redondeo de cada parte sume más que el premio.
            'local_amount' => $shareCount > 1 ? floor($localAmount * 100) / 100 : $localAmount,
        ];
    }

    private function roomWasCancelled(string $roomId) : bool
    {
        $cancelledId = GameStatus::codeToId('CANCELLED');

        return $cancelledId !== null
            && (string) BingoRoom::whereKey($roomId)->value('status_id') === (string) $cancelledId;
    }

    private function runDraw(BingoRoom $room) : array
    {
        // Limpiar caches de instancia al inicio de cada sorteo para que los datos
        // de una sala no se filtren a sorteos posteriores en el mismo worker process.
        $this->rateCache = [];
        $this->invalidateActiveCardsCache();

        $roomId = $room->id;
        Cache::forget(BingoPresenterService::undoKey((string) $roomId)); // una señal vieja no debe deshacer nada

        // Asegurar que config esté cargada
        if (! $room->relationLoaded('config')) {
            $room->load('config');
        }

        $variant = $room->config?->game_variant ?? BingoVariant::BINGO_75;
        $totalChips = BingoVariant::totalChips($variant);

        Log::info('[BingoDrawService] Iniciando sorteo', ['room_id' => $roomId, 'variant' => $variant]);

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

        $roundId = (string) $round->id;

        // 3. Cargar el patrón de la ronda (determina qué celdas deben completarse)
        $pattern = BingoPattern::find($round->bingo_pattern_id);
        if (! $pattern) {
            throw new DomainException("La ronda #{$round->round} no tiene patrón de bingo asociado.");
        }

        // Precalcular las posiciones del patrón una sola vez
        $patternPositions = $this->patternResolver->resolve($pattern, $variant);

        Log::info('[BingoDrawService] Patrón de la ronda cargado', [
            'round_id' => $roundId,
            'pattern_id' => $pattern->id,
            'pattern' => $pattern->name,
            'type' => $pattern->type_pattern,
            'positions' => $patternPositions,
        ]);

        // 2. ¿Hay un sorteo previo interrumpido para esta sala/ronda? (p.ej. el worker
        // se reinició a mitad del sorteo). La fuente de verdad son las fichas ya
        // cantadas (bingo_draws): no existe una secuencia pre-generada — cada
        // ficha se elige al momento de cantarla (ver drawNextChip), así nadie con
        // acceso a la BD puede conocer las fichas futuras.
        $alreadyDrawn = BingoDraw::where('room_id', (string) $roomId)
            ->where('round_id', $roundId)
            ->orderBy('time')
            ->orderBy('created_at')
            ->get();

        $drawnChips = $alreadyDrawn->pluck('chip')->map(fn ($c) => (int) $c)->all();

        // Defensa en profundidad: lo cantado debe ser un subconjunto sin repetidos
        // de 1..totalChips antes de confiar en ello para retomar — cubre
        // corrupción manual de la tabla o un cambio de variante a mitad de sala.
        $drawnIsValid = count($drawnChips) <= $totalChips
            && count(array_unique($drawnChips)) === count($drawnChips)
            && ! array_diff($drawnChips, range(1, $totalChips));

        if ($drawnChips !== [] && ! $drawnIsValid) {
            Log::error('[BingoDrawService] Fichas cantadas inválidas — se descartan y se reinicia el sorteo', [
                'room_id' => $roomId,
                'round_id' => $roundId,
                'found' => count($drawnChips),
                'expected_max' => $totalChips,
            ]);
        }

        // Caso especial: todos los chips ya fueron cantados pero closeRound() no se ejecutó
        // (p.ej. el worker murió justo después de crear el último BingoDraw).
        // Se cierra directamente en vez de borrar el historial y re-sortear.
        $allDone = $drawnIsValid && count($drawnChips) === $totalChips;

        $resuming = $drawnIsValid && $drawnChips !== [] && count($drawnChips) < $totalChips;

        // Resolver el intervalo aquí — antes del bloque if($resuming) — para que
        // el TTL del cache de resume y el lock distribuido usen el mismo valor.
        $this->currentInterval = $this->resolveChipInterval($room);

        if ($allDone) {
            // Todos los chips ya están en bingo_draws pero la ronda/sala no se cerró.
            // Cerrar directamente sin re-sortear ni borrar el historial.
            $drawnSoFar = $drawnChips;
            $lastDraw = $alreadyDrawn->last();

            Log::warning('[BingoDrawService] Sorteo completo sin cierre detectado — cerrando ronda', [
                'room_id' => $roomId,
                'round_id' => $roundId,
                'total_drawn' => count($drawnSoFar),
            ]);

            Cache::put("bingo:draw-state:draw:{$roomId}:{$roundId}", $drawnSoFar, max($this->currentInterval + 2, 6));

            // Verificar si ya hay ganadores registrados antes de llamar detectWinnerAndEnd.
            // Si existen BingoCardPrize para esta ronda, sólo cerramos sin re-declarar.
            $hasExistingPrizes = \App\Domains\Games\Bingo\Models\Card\CardPrize\BingoCardPrize::where('round_id', $roundId)->exists();

            if ($hasExistingPrizes) {
                Log::info('[BingoDrawService] All-done: ganadores ya registrados — cerrando sin re-declarar', [
                    'room_id' => $roomId,
                    'round_id' => $roundId,
                ]);
                $this->closeRoundAndRoom($round, $room);

                return ['success' => true, 'room_id' => $roomId, 'total_chips' => count($drawnSoFar), 'winner' => null, 'alreadyFinished' => true];
            }

            if ($result = $this->detectWinnerAndEnd($room, $round, $pattern, $patternPositions, $drawnSoFar, (int) $lastDraw->id)) {
                return $result;
            }

            // Sin ganador tras revisar todos los chips
            $this->closeRoundAndRoom($round, $room);
            $this->alertRoundWithoutWinner($room, $round);
            broadcast(new BingoGameEnded(
                roomId: (int) $roomId,
                drawId: (int) ($lastDraw->id ?? 0),
                hasWinner: false,
                totalDrawn: count($drawnSoFar),
                winners: [],
                prize: (float) ($room->prize_pool ?? 0),
                endTime: now()->toISOString(),
            ));
            $this->auditLogger->log($room, BingoRoomAuditLogger::EVENT_DRAW_FINISHED, 'system', 'Sorteo completado sin ganador (all-done recovery)', ['total_drawn' => count($drawnSoFar)]);

            return ['success' => true, 'room_id' => $roomId, 'total_chips' => count($drawnSoFar), 'winner' => null];
        }
        if ($resuming) {
            $drawnSoFar = $drawnChips;
            $lastDraw = $alreadyDrawn->last();
            $startIndex = count($drawnSoFar);

            Log::warning('[BingoDrawService] Retomando sorteo interrumpido', [
                'room_id' => $roomId,
                'round_id' => $roundId,
                'ya_cantadas' => $startIndex,
                'total' => $totalChips,
            ]);

            // Refrescar cache antes del broadcast: clientes que hagan resync HTTP
            // justo durante el resume recibirán el snapshot correcto en lugar de
            // un cache expirado o del crash anterior. TTL provisional hasta que el
            // loop de fichas lo refresque con el intervalo correcto.
            Cache::put("bingo:draw-state:draw:{$roomId}:{$roundId}", $drawnSoFar, max($this->currentInterval + 2, 6));

            // Reemitir GameStarted al recuperar: el intento anterior pudo haber
            // persistido la primera bola y fallado antes de entregar este evento.
            // Los clientes deben tratar GameStarted como idempotente por draw_id.
            $firstDraw = $alreadyDrawn->first();
            $this->broadcastReliably(new BingoGameStarted((int) $roomId, (int) $firstDraw->id));
            $this->broadcastReliably(new BingoNumberCalled((int) $lastDraw->chip, $roomId, count($drawnChips)));

            // Verificar si ya hay ganadores antes de llamar detectWinnerAndEnd en resume,
            // para evitar re-declarar un ganador ya procesado y re-emitir BingoWinnerDeclared.
            // IMPORTANTE: si hay premios existentes y el resume termina sin detectar un nuevo
            // ganador, el loop de fichas restantes caería al bloque "sin ganador" y emitiría
            // BingoGameEnded(hasWinner:false) — incorrecto. Por eso retornamos aquí directamente
            // para que el draw job finalice correctamente y el payout sea retomado por el cron.
            $hasExistingPrizes = \App\Domains\Games\Bingo\Models\Card\CardPrize\BingoCardPrize::where('round_id', $roundId)->exists();

            if ($hasExistingPrizes) {
                Log::info('[BingoDrawService] Resume: ganadores ya registrados — cerrando ronda sin re-declarar', [
                    'room_id' => $roomId,
                    'round_id' => $roundId,
                ]);
                $this->closeRoundAndRoom($round, $room);

                return ['success' => true, 'room_id' => $roomId, 'total_chips' => count($drawnSoFar), 'winner' => null, 'alreadyFinished' => true];
            }
            if ($result = $this->detectWinnerAndEnd($room, $round, $pattern, $patternPositions, $drawnSoFar, (int) $lastDraw->id)) {
                return $result;
            }
        } else {
            // Limpiar sorteos previos de la ronda activa únicamente — no tocar
            // draws de rondas ya FINISHED para no destruir el historial de auditoría
            // en juegos multi-ronda.
            DB::transaction(function() use ($roomId, $roundId) {
                BingoDraw::where('room_id', $roomId)->where('round_id', $roundId)->delete();
                // Filas legadas: antes se pre-generaba la secuencia completa aquí.
                BingoDrawCode::where('room_id', $roomId)->where('round_id', $roundId)->delete();
            });

            // En vivo: la primera bola también la da el presentador.
            $hostChip = null;
            if ($this->isHostPaced($room)) {
                $hostChip = $this->awaitHostSignal($room, first: true);

                if ($this->roomWasCancelled((string) $roomId)) {
                    return ['success' => true, 'room_id' => $roomId, 'total_chips' => 0, 'winner' => null, 'cancelled' => true];
                }
            }

            // Retraso real de inicio (hora programada → primera ficha) para la vista de sorteos en vivo.
            if ((int) ($round->round ?? 1) <= 1) {
                BingoStartStats::record($room);
            }

            // 4. Primera ficha (elegida ahora, no pre-generada) + GameStarted
            $firstChip = $this->resolveHostChip($hostChip, $totalChips, [], (string) $roomId) ?? $this->drawNextChip($totalChips, [], (string) $roundId);
            $firstDraw = $this->createDrawRecord($roomId, $roundId, $firstChip, 0, $variant, [$firstChip]);

            try {
                $this->broadcastReliably(new BingoGameStarted((int) $roomId, (int) $firstDraw->id));
                $this->broadcastReliably(new BingoNumberCalled($firstChip, $roomId, 1));
            } catch (Throwable $e) {
                Log::error('[BingoDrawService] Falló la emisión inicial — se detiene para reintentar desde la ficha persistida', [
                    'room_id' => $roomId,
                    'draw_id' => $firstDraw->id,
                    'error' => $e->getMessage(),
                ]);

                throw $e;
            }
            $this->auditLogger->log($room, BingoRoomAuditLogger::EVENT_DRAW_STARTED, 'system', 'Sorteo iniciado', ['round_id' => (string) $roundId, 'variant' => $variant]);

            $drawnSoFar = [$firstChip];
            $startIndex = 1;

            if ($result = $this->detectWinnerAndEnd($room, $round, $pattern, $patternPositions, $drawnSoFar, $firstDraw->id)) {
                return $result;
            }
        }

        // 6. Fichas restantes
        // $this->currentInterval ya fue resuelto antes del bloque resume (arriba).
        $interval = $this->currentInterval;

        for ($i = $startIndex; $i < $totalChips; $i++) {
            // sleep() intencional — este método siempre corre en el worker dedicado
            // 'bingo-draw' (StartBingoDrawJob, $timeout=0), nunca en el servidor web.
            $hostChip = null;
            if ($this->isHostPaced($room)) {
                $hostChip = $this->awaitHostSignal($room);
            } elseif ($interval > 0) {
                sleep($interval);
            }

            $this->currentChipIndex = $i;

            if ($hostChip === self::HOST_UNDO) {
                if ($this->undoLastChip($room, $roundId, $drawnSoFar)) {
                    array_pop($drawnSoFar);
                }
                // La siguiente vuelta repite la posición de la bola deshecha.
                $i = count($drawnSoFar) - 1;

                continue;
            }

            // Sorteo anulado por un superadmin mientras corría (voidStartedDraw):
            // no cantar más fichas ni declarar ganadores.
            if ($this->roomWasCancelled((string) $roomId)) {
                Log::warning('[BingoDrawService] Sala cancelada durante el sorteo — se detiene', [
                    'room_id' => $roomId,
                    'drawn' => count($drawnSoFar),
                ]);

                return ['success' => true, 'room_id' => $roomId, 'total_chips' => count($drawnSoFar), 'winner' => null, 'cancelled' => true];
            }

            // La ficha se elige recién ahora, entre las que faltan.
            $chip = $this->resolveHostChip($hostChip, $totalChips, $drawnSoFar, (string) $roomId) ?? $this->drawNextChip($totalChips, $drawnSoFar, (string) $roundId);
            // time = segundos transcurridos desde la primera ficha (índice * intervalo).
            // Nunca 0 para que el ORDER BY time preserve el orden de inserción.
            // ORDEN CRÍTICO: persist → broadcast → append a $drawnSoFar → detectWinner.
            // detectWinnerAndEnd ve el chip solo después de que el broadcast salió,
            // evitando un payout por una ficha que los clientes nunca recibieron.
            $draw = $this->createDrawRecord($roomId, $roundId, $chip, $i * max($interval, 1), $variant, [...$drawnSoFar, $chip]);

            try {
                $this->broadcastReliably(new BingoNumberCalled((int) $chip, $roomId, $i + 1));
            } catch (Throwable $e) {
                Log::error('[BingoDrawService] Falló la emisión de una ficha — se detiene para reintentar desde la ficha persistida', [
                    'room_id' => $roomId,
                    'draw_id' => $draw->id,
                    'chip' => $chip,
                    'error' => $e->getMessage(),
                ]);

                throw $e;
            }
            // Append después del broadcast: detectWinnerAndEnd no verá el chip
            // hasta aquí, garantizando que los clientes ya lo recibieron.
            $drawnSoFar[] = $chip;
            $this->beatHeartbeat((string) $roomId);

            if (($totalChips - count($drawnSoFar)) <= 10) {
                try {
                    $this->broadcastPlayersProgress($room, $patternPositions, $drawnSoFar);
                } catch (Throwable $e) {
                    Log::warning('[BingoDrawService] Error al emitir progreso de jugadores', [
                        'room_id' => $roomId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if ($result = $this->detectWinnerAndEnd($room, $round, $pattern, $patternPositions, $drawnSoFar, $draw->id)) {
                return $result;
            }
        }

        // 7. Sorteo completo sin ganador — cerrar ronda y sala si es la final
        $lastDraw = BingoDraw::where('room_id', (string) $roomId)
            ->where('round_id', $roundId)
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->first();

        $this->closeRoundAndRoom($round, $room);
        $this->alertRoundWithoutWinner($room, $round);

        broadcast(new BingoGameEnded(
            roomId: (int) $roomId,
            drawId: (int) ($lastDraw?->id ?? 0),
            hasWinner: false,
            totalDrawn: count($drawnSoFar),
            winners: [],
            prize: (float) ($room->prize_pool ?? 0),
            endTime: now()->toISOString(),
        ));

        $this->auditLogger->log($room, BingoRoomAuditLogger::EVENT_DRAW_FINISHED, 'system', 'Sorteo completado sin ganador', ['total_drawn' => count($drawnSoFar)]);

        Log::info('[BingoDrawService] Sorteo completado sin ganador', [
            'room_id' => $roomId,
            'drawn' => count($drawnSoFar),
            'pattern' => $pattern->name,
        ]);

        return ['success' => true, 'room_id' => $roomId, 'total_chips' => count($drawnSoFar), 'winner' => null];
    }

    /**
     * Terminó una ronda y quedan más: la siguiente empieza tras la pausa de
     * la sala (bingo_rooms_config.round_pause_seconds) o, si no la tiene, la
     * global config('bingo.round_pause_seconds'). Se fija su start_time (runDraw no
     * la arranca antes), se despacha el sorteo para ese momento y se avisa a
     * los clientes para la cuenta regresiva. Antes la ronda siguiente empezaba
     * en el próximo minuto del cron, sin aviso ni pausa.
     */
    private function scheduleNextRound(BingoRoom $room) : void
    {
        $next = BingoRound::where('room_id', (string) $room->id)
            ->where('status', 'ACTIVE')
            ->orderBy('round')
            ->first();

        if (! $next) {
            return;
        }

        $pause = $room->config?->round_pause_seconds ?? config('bingo.round_pause_seconds', 30);
        $startsAt = now()->addSeconds(max(0, (int) $pause));
        $next->forceFill(['start_time' => $startsAt])->save();

        // El job corre recién al terminar la pausa (el cierre ya está
        // confirmado); si este cierre se revirtiera, la ronda seguiría ACTIVE y
        // runDraw la tomaría igual. El aviso a los clientes es informativo.
        \App\Domains\Games\Bingo\Jobs\StartBingoDrawJob::dispatch((string) $room->id)->delay($startsAt);

        try {
            broadcast(new \App\Domains\Games\Bingo\Events\BingoRoundStarting((int) $room->id, (int) $next->round, $startsAt->toIso8601String()));
        } catch (Throwable $e) {
            Log::warning('[BingoDrawService] No se pudo avisar el inicio de la próxima ronda', [
                'room_id' => $room->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Borra la última bola de la ronda (la pidió el presentador) y avisa a los clientes.
     * Solo si la ronda aún no tiene premios; devuelve si se deshizo. La caché de
     * draw-state queda con las bolas restantes para que un resync no la reponga.
     *
     * @param int[] $drawnSoFar
     */
    private function undoLastChip(BingoRoom $room, string $roundId, array $drawnSoFar) : bool
    {
        $by = $this->pendingUndoBy;
        $this->pendingUndoBy = null;

        if ($drawnSoFar === []) {
            return false;
        }

        $last = DB::transaction(function() use ($roundId, $room) {
            if (\App\Domains\Games\Bingo\Models\Card\CardPrize\BingoCardPrize::where('round_id', $roundId)->exists()) {
                return null;
            }
            $draw = BingoDraw::where('room_id', (string) $room->id)->where('round_id', $roundId)
                ->orderByDesc('time')->orderByDesc('created_at')->orderByDesc('id')->lockForUpdate()->first();
            $draw?->delete();

            return $draw;
        });

        if (! $last) {
            return false;
        }

        $chip = (int) $last->chip;
        $remaining = array_slice($drawnSoFar, 0, -1);
        Cache::put("bingo:draw-state:draw:{$room->id}:{$roundId}", $remaining, max($this->currentInterval + 2, 6));
        $this->beatHeartbeat((string) $room->id);

        try {
            $this->broadcastReliably(new \App\Domains\Games\Bingo\Events\BingoNumberUndone($chip, (int) $room->id, count($remaining)));
        } catch (Throwable $e) {
            Log::warning('[BingoDrawService] No se pudo emitir el deshacer de la bola', ['room_id' => $room->id, 'chip' => $chip, 'error' => $e->getMessage()]);
        }

        try {
            $this->auditLogger->log($room, BingoRoomAuditLogger::EVENT_PRESENTER_UNDO, 'presenter', "Bola {$chip} deshecha por el presentador", ['chip' => $chip, 'remaining' => count($remaining)], $by);
        } catch (Throwable $e) {
            report($e);
        }

        return true;
    }
}
