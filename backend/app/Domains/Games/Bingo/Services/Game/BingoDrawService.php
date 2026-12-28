<?php

namespace App\Domains\Games\Bingo\Services\Game;

use App\Domains\Games\Bingo\Events\BingoGameEnded;
use App\Domains\Games\Bingo\Events\BingoGameStarted;
use App\Domains\Games\Bingo\Events\BingoNumberCalled;
use App\Domains\Games\Bingo\Events\BingoWinnerDeclared;
use App\Domains\Games\Bingo\Models\Card\BingoCard;
use App\Domains\Games\Bingo\Models\Card\CardPayment\BingoCardPayment;
use App\Domains\Games\Bingo\Models\Card\CardPrize\BingoCardPrize;
use App\Domains\Games\Bingo\Models\Draw\BingoDraw;
use App\Domains\Games\Bingo\Models\Draw\BingoDrawCode;
use App\Domains\Games\Bingo\Models\Pattern\BingoPattern;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Round\BingoRound;
use App\Domains\Games\Bingo\Models\Round\BingoRoundNearWinner;
use App\Domains\Games\Bingo\Services\Room\BingoRoomAuditLogger;
use App\Domains\Games\Bingo\Services\Winner\BingoPrizePayoutService;
use App\Domains\Games\Bingo\ValueObjects\BingoVariant;
use App\Domains\Platform\WinEvent\Services\WinEventService;
use App\Models\Games\Common\Utils\GameStatus;
use App\Models\User;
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
    private const DRAW_LOCK_MIN_TTL_SECONDS = 5400;
    private const DRAW_LOCK_SAFETY_MARGIN_SECONDS = 1800;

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

    /** Si esta ejecución ya cantó una ficha (en modo por pasos, la siguiente le toca al próximo paso). */
    private bool $drewThisRun = false;

    /** Intento de la semilla con que salió la última ficha elegida por el sistema (null = a mano). */
    private ?int $lastPickAttempt = null;

    /**
     * Modo por pasos (BINGO_DRAW_MODE=stepped, solo salas de ritmo automático): cada ejecución canta UNA ficha y
     * devuelve `deferred` en vez de dormir; el job se vuelve a encolar con retraso. Así un worker atiende muchas salas.
     */
    private bool $stepped = false;

    public function __construct(
        private readonly BingoPrizePayoutService $prizePayoutService,
        private readonly WinEventService $winEventService,
        private readonly BingoRoomAuditLogger $auditLogger,
        private readonly BingoDrawPacing $pacing,
        private readonly BingoRoundCloser $closer,
        private readonly BingoDrawPrizeResolver $prizes,
        private readonly BingoWinnerClaimer $claimer,
        private readonly BingoDrawHeartbeat $heartbeat,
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
        return $this->claimer->claim(
            $room,
            $round,
            $pattern,
            $cardId,
            $lastDrawId,
            $isLuckyWinner,
            $shareCount,
            onCardWon: fn () => $this->invalidateActiveCardsCache(),
        );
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

    public function startDraw(BingoRoom $room, bool $stepped = false) : array
    {
        $this->stepped = $stepped;
        $this->drewThisRun = false;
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
        $expectedDrawSeconds = BingoVariant::totalChips($variant) * $this->pacing->resolveChipInterval($room);
        if ($this->pacing->isHostPaced($room)) {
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
            if (! $this->heartbeat->isStale($roomId, $this->pacing->resolveChipInterval($room))) {
                Log::warning('[BingoDrawService] Otro worker ya tiene el lock del sorteo — abortando duplicado', [
                    'room_id' => $roomId,
                ]);

                return ['success' => false, 'room_id' => $roomId, 'reason' => 'lock_held'];
            }

            Log::warning('[BingoDrawService] Lock del sorteo sin latido — el worker anterior murió, se retoma', [
                'room_id' => $roomId,
                'last_heartbeat' => Cache::get(BingoDrawHeartbeat::key($roomId)),
            ]);
            $drawLock->forceRelease();

            if (! $drawLock->get()) {
                return ['success' => false, 'room_id' => $roomId, 'reason' => 'lock_held'];
            }
        }

        $deferred = false;

        try {
            $this->heartbeat->beat($roomId);

            $result = $this->runDraw($room);
            $deferred = (bool) ($result['deferred'] ?? false);

            return $result;
        } finally {
            // Entre pasos el latido se conserva: la sala sigue viva aunque ningún worker la tenga en este instante.
            if (! $deferred) {
                Cache::forget(BingoDrawHeartbeat::key($roomId));
                Cache::forget(BingoDrawHeartbeat::missingKey($roomId));
            }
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
                    $this->heartbeat->beat((string) $event->roomId);
                }
                if ((int) $delays[$attempt] > 0) {
                    sleep((int) $delays[$attempt]);
                }
            }
        }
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
        $this->closer->closeRoundAndRoom($round, $room);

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
        $this->closer->closeRoundAndRoom($round, $room);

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

    /** Invalida el cache de cartones activos — usar tras cambiar el status de un cartón. */
    private function invalidateActiveCardsCache() : void
    {
        $this->activeCardsCache = [];
        // No resetear currentChipIndex — lo actualiza el draw loop por chip.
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

    private function runDraw(BingoRoom $room) : array
    {
        // Limpiar caches de instancia al inicio de cada sorteo para que los datos
        // de una sala no se filtren a sorteos posteriores en el mismo worker process.
        $this->prizes->reset();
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
        $this->currentInterval = $this->pacing->resolveChipInterval($room);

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
                $this->closer->closeRoundAndRoom($round, $room);

                return ['success' => true, 'room_id' => $roomId, 'total_chips' => count($drawnSoFar), 'winner' => null, 'alreadyFinished' => true];
            }

            if ($result = $this->detectWinnerAndEnd($room, $round, $pattern, $patternPositions, $drawnSoFar, (int) $lastDraw->id)) {
                return $result;
            }

            // Sin ganador tras revisar todos los chips
            $this->closer->closeRoundAndRoom($round, $room);
            $this->closer->alertRoundWithoutWinner($room, $round);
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
                $this->closer->closeRoundAndRoom($round, $room);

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
            if ($this->pacing->isHostPaced($room)) {
                $hostChip = $this->pacing->awaitHostSignal($room, first: true);

                if ($this->pacing->roomWasCancelled((string) $roomId)) {
                    return ['success' => true, 'room_id' => $roomId, 'total_chips' => 0, 'winner' => null, 'cancelled' => true];
                }
            }

            // Retraso real de inicio (hora programada → primera ficha) para la vista de sorteos en vivo.
            if ((int) ($round->round ?? 1) <= 1) {
                BingoStartStats::record($room);
            }

            // 4. Primera ficha (elegida ahora, no pre-generada) + GameStarted
            $firstChip = $this->pacing->resolveHostChip($hostChip, $totalChips, [], (string) $roomId) ?? $this->drawNextChip($totalChips, [], (string) $roundId);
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
            $this->drewThisRun = true;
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
            if ($this->pacing->isHostPaced($room)) {
                $hostChip = $this->pacing->awaitHostSignal($room);
            } elseif ($this->stepped && $interval > 0) {
                // Por pasos: en vez de dormir, se cede el worker y el job vuelve después del intervalo. Un paso nunca
                // canta antes de tiempo (p. ej. si el cron encoló otro job): espera lo que falte desde la última ficha.
                $wait = $this->drewThisRun ? $interval : $this->secondsUntilNextChip($roomId, $roundId, $interval);

                if ($wait > 0) {
                    return ['success' => true, 'room_id' => $roomId, 'deferred' => true, 'delay' => $wait, 'total_chips' => count($drawnSoFar), 'winner' => null];
                }
            } elseif ($interval > 0) {
                sleep($interval);
            }

            $this->currentChipIndex = $i;

            if ($hostChip === BingoDrawPacing::HOST_UNDO) {
                if ($this->undoLastChip($room, $roundId, $drawnSoFar)) {
                    array_pop($drawnSoFar);
                }
                // La siguiente vuelta repite la posición de la bola deshecha.
                $i = count($drawnSoFar) - 1;

                continue;
            }

            // Sorteo anulado por un superadmin mientras corría (voidStartedDraw):
            // no cantar más fichas ni declarar ganadores.
            if ($this->pacing->roomWasCancelled((string) $roomId)) {
                Log::warning('[BingoDrawService] Sala cancelada durante el sorteo — se detiene', [
                    'room_id' => $roomId,
                    'drawn' => count($drawnSoFar),
                ]);

                return ['success' => true, 'room_id' => $roomId, 'total_chips' => count($drawnSoFar), 'winner' => null, 'cancelled' => true];
            }

            // La ficha se elige recién ahora, entre las que faltan.
            $chip = $this->pacing->resolveHostChip($hostChip, $totalChips, $drawnSoFar, (string) $roomId) ?? $this->drawNextChip($totalChips, $drawnSoFar, (string) $roundId);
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
            $this->drewThisRun = true;
            $this->heartbeat->beat((string) $roomId);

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

        $this->closer->closeRoundAndRoom($round, $room);
        $this->closer->alertRoundWithoutWinner($room, $round);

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

    /** Segundos que faltan para que toque la siguiente ficha (modo por pasos); 0 si ya toca o no hay fichas aún. */
    private function secondsUntilNextChip(string $roomId, string $roundId, int $interval) : int
    {
        $last = BingoDraw::where('room_id', $roomId)->where('round_id', $roundId)->max('created_at');

        if ($last === null) {
            return 0;
        }

        return max(0, $interval - (int) \Illuminate\Support\Carbon::parse($last)->diffInSeconds(now(), true));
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
        $by = $this->pacing->takeUndoBy();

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
        $this->heartbeat->beat((string) $room->id);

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
