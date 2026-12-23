<?php

namespace App\Events\Games\Stop;

class StopStopPressed extends StopGameEvent
{
    public static function name() : string
    {
        return 'stop.pressed';
    }
}
