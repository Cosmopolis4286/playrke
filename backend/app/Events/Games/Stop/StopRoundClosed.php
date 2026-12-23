<?php

namespace App\Events\Games\Stop;

class StopRoundClosed extends StopGameEvent
{
    public static function name() : string
    {
        return 'round.closed';
    }
}
