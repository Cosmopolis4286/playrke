<?php

namespace App\Events\Games\Stop;

/** Alguien entró o salió de la sala de espera: lleva la lista de jugadores (id y nombre, sin puntos). */
class StopPlayersChanged extends StopGameEvent
{
    public static function name() : string
    {
        return 'players.changed';
    }
}
