<?php

namespace App\Events\Games\Stop;

class StopGameFinished extends StopGameEvent
{
    public static function name() : string
    {
        return 'game.finished';
    }
}
