<?php

namespace App\Events\Games\Stop;

class StopRoundStarted extends StopGameEvent
{
    public static function name() : string
    {
        return 'round.started';
    }
}
