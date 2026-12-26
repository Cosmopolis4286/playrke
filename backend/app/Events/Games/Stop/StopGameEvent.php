<?php

namespace App\Events\Games\Stop;

use App\Events\Games\Stop\Concerns\BroadcastsOnStopQueue;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Queue\SerializesModels;

/**
 * Base de los eventos en vivo de Stop: todos viajan por el canal privado
 * `stop.game.{gameId}` (solo jugadores y anfitrión) con la hora del servidor.
 */
abstract class StopGameEvent implements ShouldBroadcast
{
    use BroadcastsOnStopQueue;
    use SerializesModels;

    public readonly int $serverTimestampMs;

    /** @param array<string, mixed> $payload */
    public function __construct(public readonly string $gameId, public readonly array $payload)
    {
        $this->serverTimestampMs = (int) round(microtime(true) * 1000);
    }

    public function broadcastAs() : string
    {
        return 'stop.' . static::name();
    }

    public function broadcastOn() : PrivateChannel
    {
        return new PrivateChannel("stop.game.{$this->gameId}");
    }

    public function broadcastWith() : array
    {
        // Hora del servidor al PUBLICAR (no al crear el aviso): el cliente sincroniza su reloj con ella y la cola añade un retraso entre ambos momentos.
        return ['game_id' => $this->gameId, 'server_timestamp' => (int) round(microtime(true) * 1000)] + $this->payload;
    }

    /** Sufijo del nombre del evento: se emite como `stop.{name}`. */
    abstract public static function name() : string;
}
