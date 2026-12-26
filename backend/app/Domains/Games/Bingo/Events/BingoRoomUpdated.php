<?php

namespace App\Domains\Games\Bingo\Events;

use App\Domains\Games\Bingo\Events\Concerns\BroadcastsOnBingoQueue;
use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Queue\SerializesModels;

/**
 * Evento emitido cuando el estado público de una sala cambia.
 *
 * Escenarios que lo disparan:
 *  - Generación de cartones (prize_pool, total_players y total_cards cambian)
 *
 * Canal: bingo.room.{roomId} (público, sin autenticación, roomId = ID Snowflake)
 * Evento: RoomUpdated
 *
 * Payload recibido en el cliente:
 * {
 *   room_id:        string  — ID Snowflake de la sala (coincide con BingoGameRoom.id)
 *   prize_pool:     float   — Bote acumulado actualizado
 *   total_players:  int     — Total de jugadores en la sala
 *   total_cards:    int     — Total de cartones vendidos en la sala
 *   card_price_usd: float   — Precio base del cartón en USD
 * }
 */
final class BingoRoomUpdated implements ShouldBroadcast
{
    use BroadcastsOnBingoQueue;
    use SerializesModels;

    public function __construct(
        /** ID Snowflake de la sala (coincide con BingoGameRoom.id en el frontend) */
        public readonly string $roomId,
        /** Bote acumulado actualizado */
        public readonly float $prizePool,
        /** Total de jugadores en la sala */
        public readonly int $totalPlayers,
        /** Precio base del cartón en USD */
        public readonly float $cardPriceUsd,
        /** Total de cartones vendidos en la sala */
        public readonly int $totalCards = 0,
        /** Código de estado de la sala (null = sin cambio de estado) */
        public readonly ?string $statusCode = null,
        /** Premio casa llena (null = sin cambio) */
        public readonly ?float $fullHousePrize = null,
        /** Premio serial (null = sin cambio) */
        public readonly ?float $serialPrize = null,
        /**
         * ID numérico de la sala. La página de juego y el lobby individual se suscriben a
         * `bingo.room.{id numérico}`, mientras que el listado de salas lo hace con el ID
         * hasheado (`$roomId`, el que usa en rooms[].id). El evento sale por ambos canales:
         * antes cada emisor elegía un solo formato (hash, uuid o numérico) y quien escuchaba
         * en el otro nunca recibía la actualización.
         */
        public readonly ?string $numericRoomId = null,
    ) {
    }

    public function broadcastAs() : string
    {
        return 'RoomUpdated';
    }

    /**
     * Forzar transmisión inmediata sin cola
     */
    public function broadcastConnection()
    {
        return 'reverb';
    }

    /** @return array<int, Channel> */
    public function broadcastOn() : array
    {
        $ids = array_values(array_unique(array_filter([$this->roomId, $this->numericRoomId], static fn ($id) => $id !== null && $id !== '')));

        return array_map(static fn (string $id) => new Channel("bingo.room.{$id}"), $ids);
    }

    public function broadcastWith() : array
    {
        $payload = [
            'room_id' => $this->roomId,
            'prize_pool' => $this->prizePool,
            'total_players' => $this->totalPlayers,
            'total_cards' => $this->totalCards,
            'card_price_usd' => $this->cardPriceUsd,
        ];

        if ($this->statusCode !== null) {
            $payload['status_code'] = $this->statusCode;
        }

        if ($this->fullHousePrize !== null) {
            $payload['full_house_prize'] = $this->fullHousePrize;
        }

        if ($this->serialPrize !== null) {
            $payload['serial_prize'] = $this->serialPrize;
        }

        return $payload;
    }
}
