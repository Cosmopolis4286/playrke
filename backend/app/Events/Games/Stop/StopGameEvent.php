<?php

namespace App\Events\Games\Stop;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

/**
 * Base de los eventos en vivo de Stop: todos viajan por el canal privado
 * `stop.game.{gameId}` (solo jugadores y anfitrión) con la hora del servidor.
 */
abstract class StopGameEvent implements ShouldBroadcastNow
{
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
        return ['game_id' => $this->gameId, 'server_timestamp' => $this->serverTimestampMs] + $this->payload;
    }

    /** Sufijo del nombre del evento: se emite como `stop.{name}`. */
    abstract public static function name() : string;
}
