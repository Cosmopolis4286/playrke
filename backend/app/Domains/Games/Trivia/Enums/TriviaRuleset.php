<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Enums;

/**
 * Conjunto de reglas de una sala de Trivia. Es independiente del modo de juego
 * (game_mode_id): el modo define la estructura (libre, equipos, duelo) y el
 * ruleset define las reglas (Trivia clásica o Trivia Battle).
 */
enum TriviaRuleset : string
{
    public function label() : string
    {
        return match ($this) {
            self::CLASSIC => 'Clásica',
            self::BATTLE => 'Battle',
        };
    }
    case BATTLE = 'battle';
    case CLASSIC = 'classic';
}
