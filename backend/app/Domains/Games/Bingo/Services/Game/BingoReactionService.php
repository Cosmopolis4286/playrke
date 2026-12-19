<?php

declare(strict_types=1);

namespace App\Domains\Games\Bingo\Services\Game;

use App\Domains\Games\Bingo\Events\BingoReaction;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use DomainException;
use Illuminate\Support\Facades\Cache;

/**
 * Emite reacciones de sala con dos frenos: lista cerrada de emojis y un
 * intervalo mínimo por jugador (Cache::add es atómico: evita ráfagas aunque
 * lleguen en paralelo). Además de las salas FINISHED/canceladas no se reacciona.
 */
final class BingoReactionService
{
    /** Segundos mínimos entre reacciones del mismo jugador en la misma sala. */
    public const COOLDOWN_SECONDS = 2;

    /**
     * @param string $actorKey identificador estable del emisor (user:ID o ext:ID); no se difunde
     *
     * @throws DomainException
     */
    public function react(BingoRoom $room, string $actorKey, string $emoji) : void
    {
        if (! in_array($emoji, BingoReaction::ALLOWED, true)) {
            throw new DomainException('Reacción no válida.');
        }

        if ($room->status?->code === 'FINISHED') {
            throw new DomainException('La sala ya terminó.');
        }

        if (! Cache::add("bingo:reaction:{$room->id}:{$actorKey}", 1, self::COOLDOWN_SECONDS)) {
            throw new DomainException('Espera un momento antes de reaccionar de nuevo.');
        }

        broadcast(new BingoReaction((int) $room->id, $emoji));
    }
}
