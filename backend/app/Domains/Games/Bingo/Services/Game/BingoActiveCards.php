<?php

namespace App\Domains\Games\Bingo\Services\Game;

use App\Domains\Games\Bingo\Models\Card\BingoCard;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Cartones elegibles de la sala, cacheados en memoria durante la corrida del sorteo (se recargan cada
 * ACTIVE_CARDS_REFRESH_INTERVAL fichas para ver pagos que cambian). Extraído de BingoDrawService.
 */
final class BingoActiveCards
{
    /** Número de fichas entre cada verificación de compras mid-sorteo. */
    private const ACTIVE_CARDS_REFRESH_INTERVAL = 5;

    /**
     * Keyed por json_encode($with) para evitar que el progreso de jugadores (['roomUser.user']) envenene la caché
     * de la detección de ganadores (['roomUser.user','cardLot']).
     *
     * @var array<string, \Illuminate\Support\Collection<int, BingoCard>>
     */
    private array $activeCardsCache = [];

    private ?string $activeCardsCacheRoomId = null;

    /** Índice de la ficha actual (0-based): el refresco periódico es "cada N chips reales", no "cada N llamadas". */
    private int $currentChipIndex = 0;

    public function get(BingoRoom $room, array $with) : \Illuminate\Support\Collection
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

    /** Invalida el cache de cartones activos — usar tras cambiar el status de un cartón. */
    public function invalidate() : void
    {
        $this->activeCardsCache = [];
        // No resetear currentChipIndex — lo actualiza el draw loop por chip.
    }

    public function setChipIndex(int $index) : void
    {
        $this->currentChipIndex = $index;
    }
}
