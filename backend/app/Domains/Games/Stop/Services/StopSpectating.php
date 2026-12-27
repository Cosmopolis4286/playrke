<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopRoom;

/**
 * Quién puede MIRAR una partida sin jugarla. Solo salas públicas, y solo mientras se juega (o unos minutos tras terminar,
 * para ver el resultado). Una sala privada nunca se puede mirar: solo la ven sus jugadores.
 *
 * Mirar no da ventaja ni filtra nada: el espectador recibe el mismo estado que un jugador (sin respuestas de una ronda
 * abierta; la revisión solo con la ronda cerrada), y no puede responder, pulsar STOP, reportar ni votar (esas acciones ya
 * exigen ser jugador de la partida).
 */
final class StopSpectating
{
    public function canWatch(StopGame $game) : bool
    {
        if (! config('stop.spectate.enabled')) {
            return false;
        }

        $room = StopRoom::query()->find($game->room_id);
        if (! $room || $room->visibility !== 'public') {
            return false;
        }

        return match ($game->status) {
            StopGameStatus::PLAYING->value => true,
            StopGameStatus::FINISHED->value => $game->finished_at !== null
                && $game->finished_at->gt(now()->subMinutes((int) config('stop.spectate.finished_minutes'))),
            default => false,
        };
    }

    public function canWatchId(string $gameId) : bool
    {
        $game = StopGame::query()->find($gameId);

        return $game !== null && $this->canWatch($game);
    }
}
