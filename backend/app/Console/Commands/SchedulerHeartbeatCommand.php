<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Ops\Heartbeat;
use Illuminate\Console\Command;

/** Latido por minuto del scheduler: lo lee `ops:health scheduler` (healthcheck de Docker). */
class SchedulerHeartbeatCommand extends Command
{
    protected $description = 'Escribe el latido del scheduler para el healthcheck de Docker';

    protected $signature = 'ops:scheduler-heartbeat';

    public function handle() : int
    {
        Heartbeat::schedulerBeat();

        return self::SUCCESS;
    }
}
