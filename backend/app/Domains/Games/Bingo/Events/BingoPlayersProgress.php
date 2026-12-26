<?php

namespace App\Domains\Games\Bingo\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

class BingoPlayersProgress implements ShouldBroadcastNow
{
    use SerializesModels;

    /** @var array<int, array{user_id: int, user_name: string, missing: int}> */
    public array $players;

    public int $roomId;

    public function __construct(int $roomId, array $players)
    {
        $this->roomId = $roomId;
        $this->players = $players;
    }

    public function broadcastAs()
    {
        return 'PlayersProgress';
    }

    public function broadcastOn()
    {
        return new Channel("bingo.room.{$this->roomId}");
    }

    public function broadcastWith()
    {
        // El canal es público. Mantener el ranking visual, pero sustituir
        // identidad y nombre reales por alias ordinales de esta emisión.
        $total = count($this->players);
        // El banner solo muestra a los más cercanos a ganar: enviar a TODOS los jugadores en cada ficha
        // multiplicaba el payload por el aforo de la sala (cientos de entradas × cada ficha, a cada cliente).
        $limit = max(1, (int) config('bingo.players_progress_limit', 20));
        $ranked = array_slice($this->players, 0, $limit);

        $players = array_values(array_map(
            static fn (array $player, int $index) => [
                'user_id' => $index + 1,
                'user_name' => 'Jugador ' . ($index + 1),
                'missing' => (int) ($player['missing'] ?? 0),
            ],
            $ranked,
            array_keys($ranked),
        ));

        return [
            'room_id' => $this->roomId,
            'players' => $players,
            // Total de jugadores con cartón, para que el cliente pueda mostrar «+N más».
            'total' => $total,
        ];
    }
}
