<?php

namespace App\Domains\Games\Bingo\Services\Game;

use App\Domains\Games\Bingo\Models\Pattern\BingoPattern;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Round\BingoRound;

/** Datos fijos de una corrida del sorteo (sala, ronda, patrón y variante) que comparten las fases de BingoDrawService. */
final class BingoDrawContext
{
    public function __construct(
        public readonly BingoRoom $room,
        public readonly BingoRound $round,
        public readonly BingoPattern $pattern,
        public readonly array $patternPositions,
        public readonly string $variant,
        public readonly int $totalChips,
    ) {
    }
}
