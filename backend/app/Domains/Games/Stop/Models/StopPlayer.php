<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Models;

use App\Models\BaseModel;

class StopPlayer extends BaseModel
{
    protected $casts = [
        'total_score' => 'integer',
        'position' => 'integer',
        'left_at' => 'datetime',
    ];

    protected $table = 'stop_players';
}
