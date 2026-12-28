<?php

namespace App\Domains\Games\Bingo\Services\Room;

use App\Domains\Games\Bingo\DTOs\Room\BingoRoomUpdateDTO;
use App\Domains\Games\Bingo\Exceptions\Room\BingoRoomException;
use App\Domains\Games\Bingo\Models\Card\BingoCardLot;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Round\BingoRound;
use App\Domains\Games\Bingo\ValueObjects\BingoRoomPrizeRules;
use App\Http\Resources\Games\Bingo\Room\BingoRoomResource;
use App\Models\Games\Common\PrizePool\PrizePoolType;
use Closure;

/**
 * Reglas de edición de una sala con ventas o sorteo en marcha: qué campos quedan bloqueados, si el sorteo ya empezó
 * y que no se quiten monedas con cartones vendidos. Extraído de BingoRoomCrudService.
 */
final class BingoRoomEditGuard
{
    /**
     * Precio del cartón: en modo base USD se compara el precio USD y su
     * redondeo (los precios locales se recalculan con la tasa vigente); en modo
     * manual, el precio de cada moneda que ya existía (agregar una moneda nueva
     * con su precio sí está permitido: todavía no tiene compradores).
     */
    public function cardPriceChanged(BingoRoom $room, BingoRoomUpdateDTO $dto, Closure $num) : bool
    {
        $current = $room->config;
        if ($dto->useBaseUsd !== null && (bool) $current->use_base_usd !== $dto->useBaseUsd) {
            return true;
        }

        $useBaseUsd = $dto->useBaseUsd ?? (bool) $current->use_base_usd;
        if ($useBaseUsd) {
            return ($dto->cardPriceUsd !== null && $num($current->card_price_usd) !== $num($dto->cardPriceUsd))
                || $num($current->usd_exchange_round_step) !== $num($dto->usdExchangeRoundStep);
        }

        if ($dto->cardPriceByCurrency === null) {
            return false;
        }
        foreach ($room->cardPrices as $price) {
            $key = (string) $price->currency_id;
            if (array_key_exists($key, $dto->cardPriceByCurrency)
                && $num($price->card_price) !== $num($dto->cardPriceByCurrency[$key])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Impide quitar de "monedas permitidas" una moneda que ya tenga cartones
     * vendidos (BingoCardLot activo) en la sala — dejaría esas ventas sin
     * precio de cartón asociado tras el sync de syncCardPrices().
     *
     * @param array $newAllowedCurrencies IDs de monedas que quedarán permitidas tras el update
     *
     * @throws BingoRoomException Si alguna moneda con ventas quedaría excluida
     */
    public function guardAgainstRemovingSoldCurrencies(string $roomId, array $newAllowedCurrencies) : void
    {
        $soldCurrencyIds = BingoCardLot::where('room_id', $roomId)
            ->where('status', 'ACTIVE')
            ->distinct()
            ->pluck('currency_id');

        $newAllowedSet = array_map('strval', $newAllowedCurrencies);
        $removedSoldIds = $soldCurrencyIds->reject(fn ($id) => in_array((string) $id, $newAllowedSet, true));

        if ($removedSoldIds->isEmpty()) {
            return;
        }

        $labels = \App\Models\Currency::whereIn('id', $removedSoldIds)->pluck('iso_code')->implode(', ');

        throw BingoRoomException::currencyRemovalWithSalesNotAllowed($labels ?: $removedSoldIds->implode(', '));
    }

    /**
     * Con cartones vendidos no se puede cambiar lo que el jugador "compró":
     *  - Tipo de bote y "Valor Fijo/Extra": prize_pool ya incluye los aportes
     *    de esas ventas sobre el monto inicial.
     *  - Rondas (cantidad, tipo, patrón, % / montos / premio) y %Rondas: son
     *    los premios anunciados al momento de la compra. Además syncRounds()
     *    borra y recrea las rondas en cada guardado.
     *  - Seriales, variante (los cartones ya se generaron con ese formato) y
     *    precio del cartón (mismo cartón, mismo precio para todos).
     * Siguen editables: comisión, jackpot, horario, capacidad, cartón
     * personalizado/especial, acceso privado. Quitar monedas vendidas ya tiene
     * su propio guard (guardAgainstRemovingSoldCurrencies).
     *
     * Un campo en null en el DTO se trata como "no enviado" y no se compara.
     *
     * @throws BingoRoomException Con la lista de campos que se intentó cambiar
     */
    public function guardSalesLockedFields(BingoRoom $room, BingoRoomUpdateDTO $dto) : void
    {
        $room->loadMissing(['config', 'cardPrices', 'rounds.prizes']);
        $current = $room->config;
        if (! $current) {
            return;
        }

        $num = fn ($v) => $v === null ? null : round((float) $v, 2);
        $diff = fn ($old, $new) => $new !== null && $old !== $new;
        $changed = [];

        // Bote
        if ($diff((string) $current->prize_pool_type_id, $dto->prizePoolType !== null ? (string) $dto->prizePoolType : null)) {
            $changed[] = 'el tipo de bote';
        } else {
            // En acumulativo / Premio puro el monto no aplica (el request lo descarta),
            // así que no se compara: una sala vieja con monto residual no queda bloqueada.
            $type = PrizePoolType::find($current->prize_pool_type_id);
            $roundTypes = BingoRoomPrizeRules::roundTypes($dto->roundsConfig ?? $this->roundsConfigFromRoom($room));
            if ($type && BingoRoomPrizeRules::usesInitialAmount($type->code, $roundTypes)
                && ($num($current->amount_added_prize_pool) ?? 0.0) !== ($num($dto->amountAddedPrizePool) ?? 0.0)
            ) {
                $changed[] = 'el valor fijo/extra';
            }
        }

        // Rondas
        if ($diff((int) $current->rounds, $dto->rounds)
            || ($dto->roundsConfig !== null
                && $this->normalizeRounds($this->roundsConfigFromRoom($room)) !== $this->normalizeRounds($dto->roundsConfig))
        ) {
            $changed[] = 'las rondas y sus premios';
        }
        if ($diff($num($current->rounds_pct), $num($dto->roundsPct))) {
            $changed[] = 'el % de rondas';
        }

        // Seriales
        if ($diff((bool) $current->use_serials, $dto->useSerials)
            || ($dto->useSerials && ($num($current->serials_pct) !== $num($dto->serialsPct) || (int) $current->num_serials !== (int) $dto->numSerials))
        ) {
            $changed[] = 'los seriales';
        }

        // Variante
        if ($diff($current->game_variant ?? 'BINGO_75', $dto->gameVariant)) {
            $changed[] = 'la variante de bingo';
        }

        // Precio del cartón
        if ($this->cardPriceChanged($room, $dto, $num)) {
            $changed[] = 'el precio del cartón';
        }

        if ($changed) {
            throw BingoRoomException::fieldsLockedBySales($changed);
        }
    }

    /**
     * Regla única del ciclo de vida: una sala queda protegida desde IN_PROGRESS,
     * incluso si el status global quedó desincronizado con las rondas.
     * Los callers deben tomar primero lockForUpdate sobre la sala.
     */
    public function hasStartedDraw(BingoRoom $room) : bool
    {
        if (in_array($room->status?->code, ['IN_PROGRESS', 'FINISHED'], true)) {
            return true;
        }

        if ($room->relationLoaded('rounds')) {
            return $room->rounds->contains(
                fn ($round) => in_array($round->status, ['IN_PROGRESS', 'FINISHED'], true),
            );
        }

        return BingoRound::where('room_id', (string) $room->id)
            ->whereIn('status', ['IN_PROGRESS', 'FINISHED'])
            ->exists();
    }

    /**
     * Forma canónica de roundsConfig para comparar: solo los campos que definen
     * el premio de cada ronda según su tipo (ignora prizeName, claves de más, etc.).
     */
    public function normalizeRounds(array $roundsConfig) : array
    {
        return array_values(array_map(function($r) {
            $type = $r['prizeType'] ?? 'percentage';
            $fixed = [];
            if ($type === 'fixed') {
                foreach (($r['prizeValueByCurrency'] ?? []) as $cur => $v) {
                    $fixed[(string) $cur] = $v === null || $v === '' ? null : round((float) $v, 2);
                }
                ksort($fixed);
            }

            return [
                'type' => $type,
                'pattern' => (string) ($r['bingoPattern'] ?? ''),
                // 0 y null = "sin %" (BingoRoomResource manda 0 cuando la ronda no tiene fila PCT)
                'pct' => $type === 'percentage' && (float) ($r['prizeValue'] ?? 0) > 0 ? round((float) $r['prizeValue'], 2) : null,
                'fixed' => $fixed,
                'prizeId' => $type === 'prize' ? (string) ($r['prizeId'] ?? '') : '',
            ];
        }, $roundsConfig));
    }

    /**
     * roundsConfig (formato del request) reconstruido desde las rondas guardadas.
     * Requiere rounds.prizes cargado (y rounds.prizes.prize si se usa prizeName).
     *
     * El valor de cada ronda vive en bingo_round_prizes, no en bingo_rounds
     * (ver syncRounds()): PCT → fila con currency_id null; FIXED → una fila por
     * moneda; OTHER → fila con prize_id. Antes copyRoom() leía
     * $round->prize_value / $round->prize_id (columnas inexistentes → null), así
     * que "copiar sala" perdía los % de las rondas y los premios físicos.
     */
    public function roundsConfigFromRoom(BingoRoom $room) : array
    {
        return $room->rounds
            ->sortBy('round')
            ->values()
            ->map(function($r) {
                $prizeType = match ($r->prize_type) {
                    'PCT' => 'percentage',
                    'FIXED' => 'fixed',
                    default => 'prize',
                };

                $pctEntry = $r->prizes->first(fn ($p) => $p->currency_id === null && $p->prize_id === null);
                $prizeEntry = $r->prizes->first(fn ($p) => $p->prize_id !== null);

                $config = [
                    'prizeType' => $prizeType,
                    'bingoPattern' => $r->bingo_pattern_id,
                    'prizeValue' => $prizeType === 'percentage' && $pctEntry ? (float) $pctEntry->prize_value : null,
                    'prizeId' => $prizeType === 'prize' ? $prizeEntry?->prize_id : null,
                    'prizeName' => $prizeType === 'prize' ? ($prizeEntry?->prize?->name ?? null) : null,
                ];

                if ($prizeType === 'fixed') {
                    $config['prizeValueByCurrency'] = $r->prizes
                        ->filter(fn ($p) => $p->currency_id !== null)
                        ->mapWithKeys(fn ($p) => [(string) $p->currency_id => (float) $p->prize_value])
                        ->toArray();
                }

                return $config;
            })
            ->toArray();
    }
}
