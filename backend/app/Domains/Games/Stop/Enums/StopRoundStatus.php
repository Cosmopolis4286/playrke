<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Enums;

/**
 * Ciclo de una ronda: open → (stopped) → closed.
 * `stopped`: alguien pulsó ¡STOP!; los demás tienen el margen de gracia.
 */
enum StopRoundStatus : string
{
    case CLOSED = 'closed';
    case OPEN = 'open';
    case STOPPED = 'stopped';
}
