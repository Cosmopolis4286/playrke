<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Models;

use App\Models\BaseModel;

class StopGame extends BaseModel
{
    protected $casts = [
        'current_round' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    protected $table = 'stop_games';
}
