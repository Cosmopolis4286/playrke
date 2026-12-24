<?php

namespace App\Events\Games\Stop;

/** El anfitrión creó la revancha de una partida terminada: lleva solo el id de la sala nueva (nunca su código). */
class StopRematchReady extends StopGameEvent
{
    public static function name() : string
    {
        return 'rematch.ready';
    }
}
