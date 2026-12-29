<?php

namespace App\Events\Games\Stop;

/** Alguien fue expulsado de la sala: lleva solo su id (el cliente afectado muestra el aviso; los demás ya reciben la lista nueva). */
class StopPlayerRemoved extends StopGameEvent
{
    public static function name() : string
    {
        return 'player.removed';
    }
}
