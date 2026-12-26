<?php

declare(strict_types=1);

namespace App\Events\Games\Stop;

use App\Events\Games\Stop\Concerns\BroadcastsOnStopQueue;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

/**
 * Cambio en el lobby de salas públicas de Stop. Viaja por el canal privado `stop.lobby` (cualquier usuario con Stop
 * activo) y solo lleva datos que el propio lobby ya muestra: nunca el código de acceso ni nada de salas privadas.
 *
 *   upsert → `room` con el resumen público (nueva sala, entró alguien, sala llena...)
 *   remove → solo `game_id` (la partida empezó o se canceló: ya no está abierta)
 */
final class StopLobbyChanged implements ShouldBroadcast
{
    use BroadcastsOnStopQueue;

    public readonly int $serverTimestampMs;

    /** @param array<string, mixed>|null $room */
    public function __construct(public readonly string $action, public readonly string $gameId, public readonly ?array $room = null)
    {
        $this->serverTimestampMs = (int) round(microtime(true) * 1000);
    }

    public function broadcastAs() : string
    {
        return 'stop.lobby.changed';
    }

    public function broadcastOn() : PrivateChannel
    {
        return new PrivateChannel('stop.lobby');
    }

    /** @return array<string, mixed> */
    public function broadcastWith() : array
    {
        return ['action' => $this->action, 'game_id' => $this->gameId, 'room' => $this->room, 'server_timestamp' => (int) round(microtime(true) * 1000)];
    }
}
