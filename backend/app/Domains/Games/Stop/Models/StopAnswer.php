<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Models;

use App\Models\BaseModel;

class StopAnswer extends BaseModel
{
    protected $casts = [
        'points' => 'integer',
    ];

    protected $table = 'stop_answers';
}
