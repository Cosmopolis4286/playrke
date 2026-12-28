<?php

namespace App\Domains\Games\Bingo\Services\Card\Generate;

use App\Domains\Games\Bingo\Exceptions\Card\BingoCardGenerateException;
use App\Domains\Games\Bingo\Models\Card\BingoCard;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\ValueObjects\BingoVariant;

/**
 * Reglas de los cartones personalizados y especiales: validación del pedido, cuántos mueven la casilla libre y el
 * recargo de cada modalidad. Extraído de BingoPlayerCardPurchaseService.
 */
final class BingoCustomCardRules
{
    private const MAX_CUSTOM_CARD_SURCHARGE_PCT = 5.0;

    /**
     * Cuenta cuántas de las `$matrices` (cartones personalizados) tienen su única
     * casilla libre en una posición distinta a la fija de la variante — es decir,
     * cuántas efectivamente movieron la libre (mover es opcional, aunque la sala
     * lo permita, el jugador puede dejarla en su sitio de siempre).
     *
     * @param array<int, array<string, array<int, int|null>>> $matrices
     */
    public function countMovedFreeSpaceCards(string $variant, array $matrices) : int
    {
        $columns = BingoVariant::columns($variant);
        $count = 0;

        foreach ($matrices as $matrix) {
            foreach ($columns as $col) {
                $freeRowInMatrix = array_search(null, $matrix[$col['label']] ?? [], true);
                if ($freeRowInMatrix === false) {
                    continue;
                }
                if ($col['freeRow'] !== $freeRowInMatrix) {
                    $count++;
                }

                break; // ya se encontró el único null del cartón
            }
        }

        return $count;
    }

    /**
     * Máximo de cartones personalizables permitidos en una compra de `$cardCount`
     * cartones cuando la sala usa custom_card_mode = 'every_x': por cada ciclo
     * de (X normales + 1 personalizable) solo el último cartón del ciclo puede
     * personalizarse. Ej. X=3 → de cada 4 cartones consecutivos, 1 personalizable
     * (posiciones 4, 8, 12...). La regla es por proceso de compra — no se basa
     * en el histórico acumulado del jugador en la sala.
     */
    public function maxCustomCardsAllowed(int $everyX, int $cardCount) : int
    {
        if ($everyX < 1) {
            return $cardCount;
        }

        return intdiv($cardCount, $everyX + 1);
    }

    /**
     * Calcula el monto total a cobrar por los `$customCount` cartones personalizados
     * de esta compra, según la modalidad configurada en la sala (custom_card_mode):
     *
     * - 'paid' (o sin modo, retrocompatibilidad): recargo custom_card_price_pct (%)
     *   sobre el precio base, aplicado a todos los cartones personalizados.
     * - 'by_range': recargo % calculado automáticamente según el precio base del
     *   cartón en USD (ver resolveSmartCustomCardPct), sin que el admin configure
     *   un valor manual.
     * - 'free' / 'every_x': sin recargo — precio base por cartón. En 'every_x' el
     *   límite de cuántos cartones pueden personalizarse ya se validó antes de
     *   llegar aquí (ver maxCustomCardsAllowed).
     *
     * Los `$movedFreeSpaceCount` cartones (subconjunto de los personalizados que
     * además movieron la casilla libre) pagan, adicionalmente, el recargo de
     * move_free_space_mode — independiente y sumado al recargo de personalización.
     *
     * En todos los casos con recargo, cada % efectivo se acota individualmente a
     * MAX_CUSTOM_CARD_SURCHARGE_PCT como salvaguarda dura, independiente de lo
     * que tenga guardado la configuración de la sala.
     */
    public function resolveCustomCardsTotal(
        BingoRoom $room,
        float $basePrice,
        int $customCount,
        int $movedFreeSpaceCount = 0,
        ?float $cardPriceUsd = null,
    ) : float {
        $mode = $room->config?->custom_card_mode;

        $customPct = match (true) {
            $mode === 'free' || $mode === 'every_x' => 0.0,
            $mode === 'by_range' => $this->resolveSmartCustomCardPct($cardPriceUsd ?? $basePrice),
            default => (float) ($room->config?->custom_card_price_pct ?? 0),
        };
        $customPct = min($customPct, self::MAX_CUSTOM_CARD_SURCHARGE_PCT);

        $moveFreeSpaceMode = $room->config?->move_free_space_mode;
        $moveFreeSpacePct = match ($moveFreeSpaceMode) {
            'by_range' => $this->resolveSmartCustomCardPct($cardPriceUsd ?? $basePrice),
            'paid' => (float) ($room->config?->move_free_space_price_pct ?? 0),
            default => 0.0, // 'free' o null: sin recargo adicional
        };
        $moveFreeSpacePct = min($moveFreeSpacePct, self::MAX_CUSTOM_CARD_SURCHARGE_PCT);

        $regularCustomCount = $customCount - $movedFreeSpaceCount;

        $regularCustomPrice = $customPct > 0 ? round($basePrice * (1 + $customPct / 100), 4) : $basePrice;
        $movedFreeSpacePrice = round($basePrice * (1 + ($customPct + $moveFreeSpacePct) / 100), 4);

        return round($regularCustomPrice * $regularCustomCount + $movedFreeSpacePrice * $movedFreeSpaceCount, 4);
    }

    /**
     * Modalidad 'by_range': determina el % de recargo automáticamente según el
     * precio base del cartón en USD (referencia estable entre monedas). A menor
     * precio del cartón, mayor es el % relativo permitido (dentro del techo de
     * 5%) porque un monto fijo pequeño representaría un porcentaje irrisorio;
     * a mayor precio, el % baja para no encarecer demasiado el cartón.
     */
    public function resolveSmartCustomCardPct(float $cardPriceUsd) : float
    {
        return match (true) {
            $cardPriceUsd <= 10.0 => 2.0,
            $cardPriceUsd <= 50.0 => 1.5,
            default => 1.0,
        };
    }

    /**
     * Precio unitario del cartón en moneda local: precio personalizado del
     * comercio (bingo_card_prices) o, si no hay, precio base USD de la sala ×
     * tasa. Usado por vista previa y cobro.
     *
     * @return array{card_price: float, is_custom_price: bool}
     */
    public function specialCardUnitPrice(float $basePrice) : float
    {
        $pct = max(0.0, (float) config('bingo.special_card_surcharge_pct', 25));

        return round($basePrice * (1 + $pct / 100), 4);
    }

    /**
     * Valida los cartones personalizados y especiales del pedido (permisos de la sala, cantidades, límites y
     * matrices) y cuenta los que movieron la casilla libre (pagan recargo).
     *
     * @return array{customCount: int, movedFreeSpaceCount: int}
     *
     * @throws BingoCardGenerateException
     */
    public function validate(BingoRoom $room, string $userId, int $cardCount, ?array $customMatrices, int $specialCount) : array
    {
        $roomId = (string) $room->id;
        $variant = $room->config?->game_variant ?? BingoVariant::BINGO_75;

        $customCount = $customMatrices !== null ? count($customMatrices) : 0;
        $movedFreeSpaceCount = 0;

        if ($customCount > 0) {
            if (! $room->config?->allow_custom_card) {
                throw BingoCardGenerateException::customCardsNotAllowed();
            }

            if ($customCount > $cardCount) {
                throw BingoCardGenerateException::customCardsExceedCount();
            }

            if ($room->config->custom_card_mode === 'every_x') {
                $everyX = (int) ($room->config->custom_card_every_x ?? 0);
                $maxAllowed = $this->maxCustomCardsAllowed($everyX, $cardCount);
                if ($customCount > $maxAllowed) {
                    throw BingoCardGenerateException::customCardsExceedEveryXLimit($maxAllowed);
                }
            }

            $allowMoveFreeSpace = $room->config?->move_free_space_mode !== null
                && $variant === BingoVariant::BINGO_75;

            foreach ($customMatrices as $i => $matrix) {
                $error = BingoVariant::validateCustomMatrix($variant, $matrix, $allowMoveFreeSpace);
                if ($error !== null) {
                    throw BingoCardGenerateException::customCardMatrixInvalid($i + 1, $error);
                }
            }

            // Cuántos de los cartones personalizados efectivamente movieron la libre
            // (su único null está fuera de la posición fija de la variante). Solo estos
            // pagan el recargo de move_free_space_mode — mover la libre es opcional
            // incluso cuando la sala lo permite.
            if ($allowMoveFreeSpace) {
                $movedFreeSpaceCount = $this->countMovedFreeSpaceCards($variant, $customMatrices);
            }
        }

        if ($specialCount > 0) {
            if (! $room->config?->allow_special_card) {
                throw BingoCardGenerateException::specialCardsNotAllowed();
            }

            if ($specialCount > $cardCount) {
                throw BingoCardGenerateException::specialCardsExceedCount();
            }

            // Máximo por jugador en la sala (suma lo que ya compró).
            $maxSpecial = (int) ($room->config->max_special_cards ?? 0);
            $alreadySpecial = BingoCard::query()
                ->where('room_id', $roomId)
                ->where('creator_user_id', $userId)
                ->where('is_special', true)
                ->count();
            if ($maxSpecial > 0 && $alreadySpecial + $specialCount > $maxSpecial) {
                throw BingoCardGenerateException::specialCardsExceedLimit($maxSpecial);
            }
        }

        return ['customCount' => $customCount, 'movedFreeSpaceCount' => $movedFreeSpaceCount];
    }
}
