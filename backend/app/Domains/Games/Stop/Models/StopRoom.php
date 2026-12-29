<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Models;

use App\Models\BaseModel;

class StopRoom extends BaseModel
{
    protected $casts = [
        'hard_letters' => 'boolean',
        'is_practice' => 'boolean',
        'scoring' => 'array',
        'category_ids' => 'array',
        'max_players' => 'integer',
        'rounds_count' => 'integer',
        'categories_per_round' => 'integer',
        'round_seconds' => 'integer',
        'grace_seconds' => 'integer',
    ];

    protected $table = 'stop_rooms';
}
