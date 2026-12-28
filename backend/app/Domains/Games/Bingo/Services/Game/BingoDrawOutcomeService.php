<?php

namespace App\Domains\Games\Bingo\Services\Game;

use App\Domains\Games\Bingo\Events\BingoGameEnded;
use App\Domains\Games\Bingo\Models\Card\BingoCard;
use App\Domains\Games\Bingo\Models\Card\CardPrize\BingoCardPrize;
use App\Domains\Games\Bingo\Models\Pattern\BingoPattern;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Round\BingoRound;
use App\Domains\Games\Bingo\Models\Round\BingoRoundNearWinner;
use App\Domains\Games\Bingo\Services\Room\BingoRoomAuditLogger;
use App\Domains\Games\Bingo\ValueObjects\BingoVariant;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tras cada ficha: busca cartones que completaron el patrón, los reclama (con reparto si hay empate), registra
 * cuasi-ganadores y cierra la ronda/sala con el aviso de fin. Extraído de BingoDrawService.
 */
final class BingoDrawOutcomeService
{
    public function __construct(
        private readonly BingoActiveCards $activeCards,
        private readonly BingoWinnerClaimer $claimer,
        private readonly BingoRoundCloser $closer,
        private readonly BingoRoomAuditLogger $auditLogger,
    ) {
    }

    public function detect(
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

        $cards = $this->activeCards->get($room, ['roomUser.user', 'cardLot']);

        // Victoria "de suerte": quedaban pocas bolas por cantar en todo el pool
        // de la variante cuando se completó el patrón (no simplemente "el número
        // recién cantado", porque por diseño del sorteo eso siempre es cierto
        // para cualquier ganador).
        $variant = $room->config?->game_variant ?? BingoVariant::BINGO_75;
        $totalChips = BingoVariant::totalChips($variant);
        $remainingChips = $totalChips - count($drawnNumbers);
        $isLuckyWinner = $remainingChips <= BingoDrawService::LUCKY_WINNER_REMAINING_THRESHOLD;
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
            $winnerData = $this->claim($room, $round, $pattern, $cardId, $lastDrawId, $isLuckyWinner, count($winningCardIds));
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
     * Cierra ronda/sala cuando el ganador ya fue declarado por otro proceso
     * (reclamo manual vía check-bingo). No crea ni re-paga premios: solo cierra
     * y emite el fin de juego con los premios ya registrados en la ronda.
     *
     * @param \Illuminate\Support\Collection<int, BingoCardPrize> $prizes
     */
    public function endWithExistingPrizes(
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

    /**
     * Guarda quién estuvo a 1 ficha de ganar (excluye a quien ganó la ronda).
     * Es solo métrica: nunca debe afectar el cierre de la ronda.
     *
     * @param iterable<BingoCard> $nearCards
     * @param string[]            $winningCardIds
     */
    public function recordNearWinners(BingoRound $round, iterable $nearCards, array $winningCardIds, int $ballsDrawn) : void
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

    private function claim(BingoRoom $room, BingoRound $round, BingoPattern $pattern, string $cardId, int $lastDrawId, bool $isLuckyWinner = false, int $shareCount = 1) : ?array
    {
        return $this->claimer->claim($room, $round, $pattern, $cardId, $lastDrawId, $isLuckyWinner, $shareCount, onCardWon: fn () => $this->activeCards->invalidate());
    }
}
