<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Enums;

/** Estado de una sala o partida de Stop. */
enum StopGameStatus : string
{
    case CANCELLED = 'cancelled';
    case FINISHED = 'finished';
    case PLAYING = 'playing';
    case WAITING = 'waiting';
}
